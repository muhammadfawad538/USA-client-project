<?php

namespace App\Jobs;

use App\Events\SingleProductSyncEvent;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GOffer;
use App\Models\MarketplaceMatchReview;
use App\Models\G2GProduct;
use App\Models\G2GProductAttribute;
use App\Models\G2GProductAttributeGroup;
use App\Models\G2GProductAttributeRelation;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SyncLog;
use App\Services\Catalog\StoreCategory;
use App\Services\CurrencyConverter;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\Exceptions\AttributeUnresolvedException;
use App\Services\Exceptions\CategoryUnresolvedException;
use App\Services\Exceptions\G2GOfferNotFoundException;
use App\Services\Exceptions\G2GProductNotFoundException;
use App\Services\G2GProductMatcher;
use App\Services\G2GService;
use App\Services\Pricing\PricingEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SyncProductToG2GJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Which marketplace this job lists to. Everything it records is keyed by it. */
    private const MARKETPLACE = \App\Models\MarketplaceOrder::MARKETPLACE_G2G;

    /**
     * Accept a scored category without review at or above this share of shared
     * tokens. Same shape as G2GProductMatcher::CONFIDENT, kept separate because
     * category names are short — two or three shared tokens out of a handful is
     * already strong evidence, so a lower bar than the brand matcher's is fine and
     * a higher one would send almost everything to review needlessly.
     */
    private const CATEGORY_CONFIDENT = 0.5;

    /**
     * /v2/products is paginated at 100 per page. A brand with many regional
     * variants (Amazon, Apple, Google, ...) can sit well past page one, but a
     * category can also be huge -- this bounds how far a single tier's search
     * will follow `payload.after` before giving up, so one product's sync can't
     * turn into a thousand-item crawl. 10 pages (1,000 products) matches the
     * per-brand listing cap already documented in resolveG2GProduct() below.
     */
    private const MAX_PRODUCT_SEARCH_PAGES = 10;

    /**
     * The same bound, but for the category-alone tier specifically -- the one
     * reached only once both the service+brand and brand+category tiers came
     * back empty, which happens exactly when the brand isn't known locally at
     * all (a brand past G2G's 1,000-brand listing cap, or one whose service has
     * no real category for brand-based sync to ever reach). That tier has no
     * brand filter, so it returns *every* brand's products under the category --
     * "Accounts" alone already has 999 recorded products under one real
     * category in this catalogue's own snapshot, right at MAX_PRODUCT_SEARCH_PAGES's
     * edge. Kept as its own constant rather than raising MAX_PRODUCT_SEARCH_PAGES
     * itself, since the brand-scoped tiers have no evidence of needing more and
     * a uniform increase would raise live request cost everywhere for a problem
     * that is concentrated in this one fallback tier.
     */
    private const MAX_CATEGORY_ONLY_SEARCH_PAGES = 20;

    /**
     * The category-alone budget for Game Keys specifically.
     *
     * G2G models each individual PC game title as its own distinct "brand"
     * under the Gift Cards service (confirmed against this catalogue's own
     * cached data: hundreds of "Gift Cards > <Title> PC - Steam > Global"
     * rows, several already resolved to Retail Gift Cards by this job for
     * other titles). That makes Retail Gift Cards/eGift Cards a flat bucket
     * of what is effectively one brand per game -- a much larger population
     * than the ordinary gift-card brands (Amazon, Razer, Steam Wallet, ...)
     * MAX_CATEGORY_ONLY_SEARCH_PAGES was sized for. A title whose brand sits
     * past G2G's own 1,000-brand-per-service listing cap can never be found
     * this way regardless of page budget (confirmed live, separately), but a
     * less common title that IS still within that cap can still sit past
     * page 20 (2,000 items) of the category-alone listing -- tripled here,
     * Game-Keys-only, so that case isn't truncated. Every other category
     * keeps the original 20-page budget unchanged.
     */
    private const MAX_CATEGORY_ONLY_SEARCH_PAGES_GAME_KEYS = 60;

    /**
     * How many distinct G2G categories resolveBrandAndCategory() will verify
     * against live candidates before giving up. Shared across every source of
     * candidates (brand history, lexical ranking, sibling expansion, and the
     * broader fallback over whatever's left) rather than a separate budget per
     * source, so the combined worst case for one product stays bounded at
     * MAX_CATEGORY_ATTEMPTS x MAX_PRODUCT_SEARCH_PAGES requests, however many
     * categories exist in the local catalogue.
     */
    private const MAX_CATEGORY_ATTEMPTS = 8;

    /**
     * How much of the LOCAL brand text's own (meaningful) tokens must
     * reappear in the remote candidate's tokens before
     * bestBrandDiscoveryMatch() accepts it -- see that method's own
     * docblock for the full reasoning. The general floor used whenever
     * the local side has MORE than SHORT_LOCAL_TOKEN_LIMIT meaningful
     * tokens.
     */
    private const MIN_LOCAL_TOKEN_COVERAGE = 0.5;

    /**
     * Full one-directional containment (every meaningful local token
     * present in the remote candidate -- the candidate may still carry
     * its own extra tokens, such as G2G's platform decoration; that
     * direction is never required) is required instead of
     * MIN_LOCAL_TOKEN_COVERAGE only when the local side has this many
     * meaningful tokens or fewer.
     *
     * A partial-majority floor is not safe for a short local text: a
     * two-token local title sharing only its franchise word with an
     * unrelated remote title ("worms, revolution" vs "worms, rumble, pc,
     * steam") lands exactly on a 0.5 floor by coincidence -- confirmed
     * live, G2G's "Worms Rumble" was confidently selected for a "Worms
     * Revolution" product this way, while six OTHER real, unrelated
     * Worms titles sat in the same local cache.
     *
     * Not applied universally, though -- confirmed to regress a real
     * case: a Game Key whose platform column has no space
     * ("UbisoftConnect", the actual stored format for this launcher) but
     * whose own title states it WITH one ("... - Ubisoft Connect - ...")
     * leaves "ubisoft"/"connect" un-stripped by Product::normaliseTitle()'s
     * own word-boundary match, inflating the local token count with
     * leftover noise unrelated to brand identity. Requiring full
     * containment there would reject an otherwise-correct match for a
     * reason that has nothing to do with brand ambiguity. Scoped to short
     * local texts specifically (2 or fewer meaningful tokens) -- the
     * shape that is actually unsafe -- rather than applied everywhere.
     */
    private const SHORT_LOCAL_TOKEN_LIMIT = 2;

    /**
     * Generic industry/decoration vocabulary excluded from brand-discovery
     * token coverage ONLY -- never from G2GProductMatcher::normalizeBrand()
     * or its NOISE_WORDS, which stay exactly as they are and keep governing
     * the final listing-confidence decision.
     *
     * Confirmed live as a real, generic (not brand-specific) false-positive
     * source: "2K Games" shares only the single word "games" with the
     * entirely unrelated "Epic Games" -- and ten other, equally unrelated
     * "...Games"-named brands -- all tying at exactly the coverage floor
     * purely because "games" carries no actual brand identity. The same
     * shape hit "Sleeping Dogs Definitive Edition" against eight other,
     * unrelated "... Definitive Edition" titles via "definitive"/"edition"
     * alone. None of these words distinguish one brand from another; they
     * describe a kind of company or a kind of release, not a specific one,
     * so they are never counted as shared evidence here -- on EITHER side
     * of the comparison, local or remote.
     *
     * Platform words (isPlatformWord()) were deliberately NOT folded into
     * this list -- confirmed to cause a real regression ("playstation" vs
     * G2G's own "PlayStation Network" strips to nothing on the local side,
     * where it's the brand's entire identity, while the remote side still
     * has "network" left; see meaningfulBrandTokens()'s own docblock).
     * Neither confirmed bug this list targets ever shares a platform word,
     * so leaving platform words out of this exclusion costs nothing real.
     */
    private const BRAND_DISCOVERY_DECORATION_WORDS = [
        'games', 'entertainment', 'studios', 'interactive', 'edition',
        'definitive', 'ultimate', 'deluxe', 'goty', 'remastered',
        'collection', 'complete', 'bundle', 'pack',
    ];

    /**
     * A small, fixed, closed-class set of English grammatical connector
     * words -- never brand-specific, never tuned per-title. Distinct in
     * kind from BRAND_DISCOVERY_DECORATION_WORDS above: decoration words are
     * open-class industry jargon ("edition", "collection") that merely
     * happen to be too common in this domain to discriminate; these are
     * closed-class grammar with zero semantic content in any title,
     * confirmed live to let two otherwise-unrelated titles rack up shared
     * "evidence" through nothing but a preposition/conjunction -- "of" in
     * "Warhammer 40,000: Dawn of War" vs "Total War: Warhammer Call of the
     * Beastmen".
     *
     * Deliberately NOT "the": a Game Key whose platform column has no
     * space ("UbisoftConnect") but whose own title states it WITH one
     * leaves "ubisoft"/"connect" un-stripped by Product::normaliseTitle(),
     * and "The Crew 2" (G2G's own real, correct brand) sharing "the" was
     * exactly what kept that local text's coverage at the 0.5 floor --
     * confirmed live to regress that case for no gain, since the
     * full-remote-containment tier (see bestBrandDiscoveryMatch()) already
     * resolves Wolfenstein II / Wolfenstein: The New Order without needing
     * "the" removed at all. Only a word that is never load-bearing for any
     * confirmed real case belongs in this list.
     */
    private const BRAND_DISCOVERY_STOPWORDS = ['a', 'an', 'and', 'of'];

    /**
     * Canonical Game-Key platform key => every token G2G's own catalogue
     * actually uses for it, across naming eras. Scoped entirely to
     * normalizeGameKeyPlatformKey()/attributeNameHasPlatformToken() (Game
     * Key platform matching only); G2GProductMatcher's own PLATFORM_ALIASES
     * is untouched by this.
     *
     * EA rebranded its PC storefront from "Origin" to "EA App" industry-wide
     * in 2024 -- not a product-specific rename, the same class of
     * storefront/platform alias PLAYSTATION/PSN or SWITCH/NINTENDO already
     * cover. G2G's own option/brand names may still use either term
     * depending on when the listing was created, so both tokens are
     * accepted for the one canonical key.
     */
    private const GAME_KEY_PLATFORM_TOKEN_ALIASES = [
        'ea' => ['ea', 'origin'],
    ];

    /**
     * Canonical Game-Key platform keys that all mean "a PC storefront" --
     * 'steam' (collapsed from STEAM/PC/WINDOWS) and 'ea' (collapsed from
     * ORIGIN/EA/EAAPP/EAPLAY). Used only by attributeNameHasPlatformToken()'s
     * guarded bare-"PC" fallback below.
     */
    private const GAME_KEY_PC_FAMILY_KEYS = ['steam', 'ea'];

    /**
     * Every launcher-specific word any PC-family canonical key's own alias
     * list accepts, flattened into one set -- used only to detect whether a
     * bare "PC" option is actually qualified by a SPECIFIC launcher
     * ("PC - EA App") rather than stated generically ("PC - Live Server").
     * Kept in sync with GAME_KEY_PLATFORM_TOKEN_ALIASES plus the bare
     * 'steam' word itself (which has no alias entry of its own, since no
     * other spelling for it has ever been confirmed).
     */
    private const GAME_KEY_PC_FAMILY_LAUNCHER_TOKENS = ['steam', 'ea', 'origin'];

    /**
     * Every token any canonical Game-Key platform key is ever recognised by
     * -- used only by gameKeyCandidatesHavePlatformMatch() to tell "this
     * candidate states a DIFFERENT, contradicting platform" apart from
     * "this candidate states no platform at all". A candidate's own name
     * not mentioning a platform ("No Man's Sky", G2G's real, plain brand
     * cache entry) is not evidence of the wrong platform -- it is simply
     * silent on the question, exactly how G2GProductMatcher::score()'s own
     * platform bonus/penalty already treats it (only applied "if
     * ($local['platform'] && $remote['platform'])" -- never when the
     * remote states none). Confirmed necessary: treating "no platform
     * word" the same as "wrong platform word" triggered the category-wide
     * widening for every ordinary, already-confidently-matching Game Key
     * whose cached brand name simply never states a platform at all.
     */
    private const GAME_KEY_RECOGNIZED_PLATFORM_TOKENS = [
        'steam', 'pc', 'windows', 'xbox', 'playstation', 'psn', 'nintendo', 'switch', 'ea', 'origin',
    ];

    /**
     * G2G's own fixed, structural catalogue vocabulary for "this option is
     * some kind of add-on, not the base product" -- the same class of
     * term as "Base Game" itself (G2G's literal, recurring convention
     * word, confirmed across multiple franchises), never a game or
     * publisher name. Used only by selectGameKeyBaseGameOrDlcVariant()'s
     * generic Base-Game-vs-sibling rule, gated on the sibling actually
     * using one of these words -- "7 Days to Die - Key" (a title restated
     * with no edition meaning at all) must never be treated as a DLC
     * signal just for being the one other option next to "Base Game".
     */
    private const GAME_KEY_DLC_VARIANT_TERMS = [
        'dlc', 'downloadable content', 'expansion', 'add-on', 'addon', 'season pass',
    ];

    protected Product $product;

    public int $tries = 3;
    public int $backoff = 30;

    /**
     * Same reason as the catalogue sync: a throttle release burns an attempt, so a
     * three-attempt cap would fail a perfectly good product that merely arrived
     * during a busy minute. The deadline bounds it instead.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function __construct(Product $product)
    {
        // A manual, single-product push. Its own queue keeps it from waiting behind
        // a large background catalogue sync -- see g2g-bulk on the metadata jobs.
        $this->onQueue('g2g-priority');

        $this->product = $product;
    }

    public function handle(G2GService $g2gService): void
    {
        // Listing on G2G is per product and per marketplace, never implied.
        //
        // The client's requirement (6 Aug) is that G2G and G2A behave independently:
        // syncing a product to one must not push it to the other. G2A in particular
        // charges for every offer created, so a catalogue-wide broadcast would cost
        // money before a single sale. Enabling one marketplace says nothing about
        // the other, and neither is on by default.
        /*
         * A pre-order is not listed on a marketplace.
         *
         * The buyer there expects a key immediately, and selling one that does not
         * exist yet is a dispute rather than a sale. Pre-orders are the storefront's,
         * where the release date is on the page and the customer is choosing to wait.
         */
        if ($this->product->is_preorder) {
            Log::info(sprintf('[G2G SYNC] "%s" is a pre-order and is not listed on marketplaces.', $this->product->name));

            return;
        }

        $enableLiveApi = MarketplaceListing::allows($this->product->id, MarketplaceListing::MARKETPLACE_G2G);

        if (! $enableLiveApi) {
            Log::info(sprintf(
                '[G2G SYNC] "%s" is not enabled for G2G listing; prices updated locally only.',
                $this->product->name
            ));
        }

        event(new SingleProductSyncEvent($this->product->id, 'running', 'Initializing product sync...'));

        $syncLog = SyncLog::create([
            'provider'   => 'g2g',
            'type'       => 'export',
            'entity'     => 'single_product_sync',
            'status'     => 'running',
            'started_at' => now(),
            'payload'    => ['product_id' => $this->product->id, 'product_name' => $this->product->name],
        ]);

        $product = $this->product->load(['g2gMapping']);
        $mapping = $product->g2gMapping ?? G2GProductMapping::firstOrCreate(['product_id' => $product->id]);

        try {
            $pricing = $this->calculatePricing($product, $mapping);

            $finalG2GPrice     = $pricing['final_g2g_price'];
            $originalPrice     = $pricing['original_price'];
            $markupPercentage  = $pricing['markup_percentage'];
            $profitAmount      = $pricing['profit_amount'];
            $listCurrency      = $pricing['currency'] ?? $product->face_value_currency ?? 'USD';
            $faceValueCurrency = $product->face_value_currency ?? 'USD';

            $g2gProductId = $mapping->g2g_product_id ?? null;
            $categoryId   = $mapping->g2g_category_id ?? null;
            $serviceId    = null;
            $brandId      = null;

            // A manual mapping always wins, and must win immediately -- over a fresh
            // resolution and over whatever the mapping already had cached. It used
            // to apply only when $g2gProductId was still empty, which meant an
            // operator fixing a wrong match in Match Review had no effect at all
            // once the job had already cached *any* id, however wrong: the override
            // existed, was correct, and was silently never read. An operator only
            // creates one to correct what automatic resolution picked, so it must be
            // able to overrule a cached id, not just fill in a missing one.
            $override = MarketplaceProductOverride::forMarketplace(self::MARKETPLACE)
                ->where('product_id', $product->id)
                ->first();

            if ($override) {
                if ($g2gProductId && $g2gProductId !== $override->g2g_product_id) {
                    Log::info(sprintf(
                        '[MATCH] Manual override for "%s" -> %s replaces the cached id %s.',
                        $product->name, $override->g2g_product_id, $g2gProductId
                    ));
                } else {
                    Log::info("[MATCH] Manual override for \"{$product->name}\" -> {$override->g2g_product_id}");
                }

                $g2gProductId = $override->g2g_product_id;

                $existingG2GProduct = G2GProduct::where('product_id', $g2gProductId)->first();
                $categoryId = $existingG2GProduct->category_id ?? $categoryId;
                $serviceId  = $existingG2GProduct->service_id ?? null;
                $brandId    = $existingG2GProduct->brand_id ?? null;

                $this->clearReview($product);
            }

            $preFetchedCandidates = null;
            $preComputedMatch     = null;

            if (! $g2gProductId) {
                $resolution = $this->resolveBrandAndCategory($g2gService, $product);
                $categoryId = $resolution['category_id'];
                $serviceId  = $resolution['service_id'];
                $brandId    = $resolution['brand_id'];

                // The candidates and match that already proved this category
                // confident, carried straight into lookupG2GProductId() below so
                // it doesn't re-search or re-score a category resolveBrandAndCategory()
                // just verified.
                $preFetchedCandidates = $resolution['candidates'] ?? null;
                $preComputedMatch     = $resolution['match'] ?? null;
            } else {
                Log::info("Using existing G2G Product ID from Mapping: {$g2gProductId}");
            }

            $returnedOfferId = $mapping->g2g_offer_id;

            if ($enableLiveApi) {
                // Whether this run started from a mapping's cached id rather than a
                // fresh match just now. Only a cached id is a candidate for the
                // "stale, re-match once" recovery below -- a freshly resolved id
                // that G2G still rejects is a different problem, not staleness, and
                // retrying it would just repeat the same failure.
                $usedCachedProductId = (bool) $g2gProductId;

                // Computed once so the exact string sent to G2G below is the exact
                // string persistLocalOffer() writes into g2g_offers.description --
                // never recomputed between the two, however many retries this run
                // takes.
                $offerDescription = $this->buildG2GOfferDescription($product);

                if (! $g2gProductId) {
                    $g2gProductId = $this->lookupG2GProductId(
                        $g2gService, $product, $serviceId, $categoryId, $brandId, $preFetchedCandidates, $preComputedMatch
                    );
                }

                if (! $g2gProductId) {
                    // resolveG2GProduct() has already queued this product for review
                    // with the reason it declined, so the message here just points at
                    // that queue rather than repeating the detail.
                    throw new \Exception("No confident product match found on G2G for '{$product->name}'. Queued for manual review.");
                }

                try {
                    [$returnedOfferId, $apiQty] = $this->pushG2GOffer(
                        $g2gService, $product, $mapping, $g2gProductId, $finalG2GPrice, $listCurrency, $offerDescription
                    );
                } catch (G2GOfferNotFoundException $e) {
                    Log::warning(sprintf(
                        '[G2G SYNC] "%s": cached G2G offer id "%s" is stale (%s). Clearing it and creating a new offer.',
                        $product->name,
                        $mapping->g2g_offer_id,
                        $e->getMessage()
                    ));

                    // Only the offer id is bad -- productAttributes() already
                    // returned 200 for this g2g_product_id inside pushG2GOffer()
                    // above, so there is nothing to re-match. Clearing it is what
                    // makes upsertOffer() POST a new offer instead of PATCHing the
                    // dead one.
                    //
                    // Both the model and the local variable, same reason as the
                    // product-id recovery below: $returnedOfferId was already set
                    // from the mapping's old value before this block ran, so if
                    // the retry also fails, the generic catch's
                    // `$returnedOfferId ?? $mapping->g2g_offer_id` fallback must
                    // not resolve back to this same dead id.
                    $mapping->g2g_offer_id = null;
                    $mapping->save();
                    $returnedOfferId = null;

                    // One retry only, same as the product-id recovery below -- no
                    // nested try, so a second failure here propagates straight to
                    // handle()'s outer catches rather than looping.
                    [$returnedOfferId, $apiQty] = $this->pushG2GOffer(
                        $g2gService, $product, $mapping, $g2gProductId, $finalG2GPrice, $listCurrency, $offerDescription
                    );
                } catch (G2GProductNotFoundException $e) {
                    if (! $usedCachedProductId) {
                        throw $e;
                    }

                    Log::warning(sprintf(
                        '[G2G SYNC] "%s": cached G2G product id "%s" is stale (%s). Clearing it and re-matching once.',
                        $product->name,
                        $g2gProductId,
                        $e->getMessage()
                    ));

                    // Clear it now, not only in the final mapping update below -- if
                    // the re-match or the retry also fails, the generic catch block
                    // must not fall back to this same dead id via `?? $mapping->...`.
                    $mapping->g2g_product_id = null;
                    $mapping->save();
                    $g2gProductId = null;

                    $resolution = $this->resolveBrandAndCategory($g2gService, $product);
                    $categoryId = $resolution['category_id'];
                    $serviceId  = $resolution['service_id'];
                    $brandId    = $resolution['brand_id'];

                    $g2gProductId = $this->lookupG2GProductId(
                        $g2gService, $product, $serviceId, $categoryId, $brandId,
                        $resolution['candidates'] ?? null, $resolution['match'] ?? null
                    );

                    if (! $g2gProductId) {
                        throw new \Exception(
                            "The previous G2G listing for '{$product->name}' no longer exists on G2G, and no confident replacement match was found. Queued for manual review."
                        );
                    }

                    // One retry only. If this also throws, it propagates to the
                    // outer catch below same as any other failure -- no further
                    // recovery attempt, so this cannot loop.
                    [$returnedOfferId, $apiQty] = $this->pushG2GOffer(
                        $g2gService, $product, $mapping, $g2gProductId, $finalG2GPrice, $listCurrency, $offerDescription
                    );
                }

                $this->persistLocalOffer(
                    $product,
                    $g2gProductId,
                    (string) $returnedOfferId,
                    (float) $finalG2GPrice,
                    strtoupper($listCurrency),
                    $apiQty,
                    $serviceId,
                    $brandId,
                    $offerDescription
                );
            } else {
                $returnedOfferId = $mapping->g2g_offer_id ?? null; 
            }

            DB::transaction(function () use ($product, $mapping, $syncLog, $g2gProductId, $categoryId, $returnedOfferId, $finalG2GPrice, $faceValueCurrency, $originalPrice, $markupPercentage, $profitAmount, $enableLiveApi) {
                $mapping->update([
                    'g2g_product_id'                   => $g2gProductId ?? $mapping->g2g_product_id,
                    'g2g_category_id'                  => $categoryId ?? $mapping->g2g_category_id,
                    'g2g_offer_id'                     => $returnedOfferId,
                    'supplier_cost'                    => number_format($finalG2GPrice, 2, '.', ''),
                    'face_value_currency'              => $product->face_value_currency,
                    'face_value_amount'                => $product->face_value_amount,
                    'price_amount'                     => $product->price_amount,
                    'price_amount_in_payment_currency' => $product->price_amount_in_payment_currency,
                    'markup_percentage_stored'         => (string) $markupPercentage,
                    'profit_margin'                    => number_format($profitAmount, 2, '.', ''),
                    'status'                           => 'synced',
                    'error'                            => null,
                ]);

                $syncLog->update([
                    'status'       => 'success',
                    'completed_at' => now(),
                    'message'      => $enableLiveApi 
                                        ? "Live API Sync Success! Offer ID: {$returnedOfferId}" 
                                        : "Local DB Updated! Final G2G Price: {$finalG2GPrice} | Profit: {$profitAmount}",
                ]);
            });

            $extraDetails = [
                'original_price'  => number_format($originalPrice, 2, '.', ''),
                'g2g_final_price' => number_format($finalG2GPrice, 2, '.', ''),
                'profit'          => number_format($profitAmount, 2, '.', ''),
                'markup_percent'  => (string) $markupPercentage,
            ];

            event(new SingleProductSyncEvent($product->id, 'success', "{$product->name} local sync completed successfully!", $extraDetails));

        } catch (AttributeUnresolvedException $e) {
            // Not a failure to fix in code. The marketplace needs an attribute
            // nobody can decide from the product alone, so it goes to the queue
            // where a person can pin it, rather than being published as a guess.
            Log::warning(sprintf('[G2G SYNC] "%s" needs a listing attribute set by hand: %s', $product->name, $e->getMessage()));

            // An operator who already resolved this product's mapping by hand
            // ($override, loaded above) made the authoritative call -- an
            // unrelated attribute group G2G also wants decided is not a reason
            // to undo that and send it back to Manual Mapping looking unresolved
            // again. Only reopen the review when there is no override to defer to.
            if (! $override) {
                $this->queueAttributeReview($product, $e);
            }

            $mapping->update([
                'g2g_product_id'  => $g2gProductId ?? $mapping->g2g_product_id,
                'g2g_category_id' => $categoryId ?? $mapping->g2g_category_id,
                'status'          => 'needs_review',
                'error'           => Str::limit($e->getMessage(), 250),
            ]);

            $syncLog->update([
                'status'       => 'skipped',
                'completed_at' => now(),
                'message'      => 'Held for manual attribute selection. Nothing was listed.',
            ]);

            event(new SingleProductSyncEvent($product->id, 'warning', $e->getMessage()));

            return;
        } catch (CategoryUnresolvedException $e) {
            // Same reasoning as AttributeUnresolvedException: a category guessed on
            // a weak signal is how a top-up ends up filed under Gift Cards or the
            // reverse. Route it to the same review queue instead of listing it under
            // whatever scored highest, however low that was.
            Log::warning(sprintf('[G2G SYNC] "%s" needs a category set by hand: %s', $product->name, $e->getMessage()));

            $this->queueCategoryReview($product, $e);

            $mapping->update([
                'status' => 'needs_review',
                'error'  => Str::limit($e->getMessage(), 250),
            ]);

            $syncLog->update([
                'status'       => 'skipped',
                'completed_at' => now(),
                'message'      => 'Held for manual category selection. Nothing was listed.',
            ]);

            event(new SingleProductSyncEvent($product->id, 'warning', $e->getMessage()));

            return;
        } catch (ApiRateLimitException $e) {
            // Being throttled is not a failure, it is back-pressure.
            //
            // Marking the product failed here would leave the catalogue looking
            // broken after a large listing run, and the next run would treat a
            // perfectly good product as needing repair. Put the job back on the
            // queue for after the minute rolls over instead — this is what makes a
            // 50k listing run resumable rather than a wall of false failures.
            Log::info(sprintf(
                '[G2G SYNC] Throttled while listing "%s"; retrying in %ds.',
                $this->product->name,
                $e->retryAfterSeconds
            ));

            $syncLog->update([
                'status'       => 'skipped',
                'completed_at' => now(),
                'message'      => 'Held back by the G2G rate limit and queued to retry. Nothing was changed.',
            ]);

            $this->release($e->retryAfterSeconds);

            return;
        } catch (\Throwable $e) {
            // Keep whatever was resolved before the failure.
            //
            // The G2G product id is worked out early in this job but used to be
            // thrown away here, so a product that matched successfully and then
            // failed at the *offer* stage ended the run with g2g_product_id still
            // null — and G2GWebhookController looks the mapping up by exactly that
            // column, so the order could never be fulfilled. 143 of 144 rows in the
            // production table were left in that state.
            //
            // Dropping g2g_offer_id made it self-perpetuating: with no offer id on
            // record the next run tried to create the offer again rather than update
            // it, and G2G rejects that as a duplicate, so it failed the same way
            // forever.
            $mapping->update([
                'g2g_product_id'  => $g2gProductId ?? $mapping->g2g_product_id,
                'g2g_category_id' => $categoryId ?? $mapping->g2g_category_id,
                'g2g_offer_id'    => $returnedOfferId ?? $mapping->g2g_offer_id,
                'status'          => 'failed',
                'error'           => Str::limit($e->getMessage(), 250),
            ]);

            $syncLog->update([
                'status'       => 'failed',
                'completed_at' => now(),
                'message'      => $e->getMessage(),
            ]);

            event(new SingleProductSyncEvent($this->product->id, 'failed', 'Sync Failed: ' . $e->getMessage()));
            $this->fail($e);
        }
    }

    /**
     * Laravel's only hook for a job the queue itself gives up on -- tries exhausted,
     * retryUntil() expired, or a worker died mid-reservation and the next pickup found
     * attempts already over the limit. None of those reach handle()'s own try/catch,
     * so without this the product is left exactly as it was before the sync was ever
     * attempted: no SyncLog row, no mapping status, nothing in Match Reviews. Found
     * exactly this way for product 3818 ("7 Days to Die Steam Key GLOBAL") -- a
     * MaxAttemptsExceededException in failed_jobs with zero trace anywhere else.
     */
    public function failed(\Throwable $exception): void
    {
        SyncLog::create([
            'provider'     => 'g2g',
            'type'         => 'export',
            'entity'       => 'single_product_sync',
            'status'       => 'failed',
            'started_at'   => now(),
            'completed_at' => now(),
            'payload'      => ['product_id' => $this->product->id, 'product_name' => $this->product->name],
            'message'      => Str::limit($exception->getMessage(), 250),
        ]);

        G2GProductMapping::updateOrCreate(
            ['product_id' => $this->product->id],
            [
                'status' => 'failed',
                'error'  => Str::limit($exception->getMessage(), 250),
            ]
        );
    }

    /**
     * Resolve the G2G product this local product should be listed against.
     *
     * Replaces matchG2GProductSmart(), which compared only the first word of the
     * name, ignored the region entirely, and — when nothing matched — returned
     * $g2gProductList[0]. That last line is what produced listings pointing at the
     * wrong region or the wrong item: a guess presented as a match.
     *
     * Order is deliberate. A manual override always wins, then the scored matcher,
     * and if that is not confident the product goes to the review queue and nothing
     * is listed. Not listing a product costs a sale; listing the wrong one costs a
     * refund, a rating hit, and the customer.
     */
    /**
     * Overlay the attributes an operator pinned by hand.
     *
     * Whatever the match resolved, a locked attribute wins. The reason someone set
     * one is that the automatic answer was wrong, so letting the resolved value
     * survive would quietly undo their decision on the next sync — and they would
     * have no way of telling, because the listing would simply look wrong again.
     *
     * Unlocked attributes are left alone so the live catalogue entry still supplies
     * everything nobody has expressed an opinion about.
     */
    private function applyLocks(array $candidate, MarketplaceProductOverride $override): array
    {
        $locks = $override->lockedAttributes();

        if ($locks === []) {
            return $candidate;
        }

        Log::info(sprintf(
            '[MATCH] Applying %d locked attribute(s) from the manual mapping: %s.',
            count($locks),
            implode(', ', array_keys($locks))
        ));

        return $candidate + ['locked' => $locks];
    }

    /**
     * Brand + category resolution for a product with no G2G product id yet.
     *
     * Extracted so the stale-id recovery in handle() can re-run exactly this step
     * rather than duplicating it -- it used to be inline only where a mapping had
     * never been matched before.
     *
     * resolveG2GCategory() alone used to pick a single category by name and trust
     * it absolutely -- correct for Amazon (genuinely listed under "Retail Gift
     * Cards"), wrong for Apple/Razer/Google (only under the sibling "eGift
     * Cards") and wrong again for Free Fire/Mobile Legends (under "Top Up", a
     * branch whose own tokens share no words at all with "gaming gift card").
     * Neither failure is brand-specific: it is category selection having exactly
     * one guess and no way to recover once it turns out wrong.
     *
     * This verifies candidates instead of trusting the first guess: a bounded
     * sequence of categories -- one this same brand resolved to before, then
     * lexically ranked real categories and their siblings, then whatever's left
     * -- each checked against live G2G candidates through the same matcher that
     * already decides the final answer, stopping at the first one that actually
     * produces a confident match. MAX_CATEGORY_ATTEMPTS bounds the whole search
     * regardless of which source found the winner.
     *
     * @throws CategoryUnresolvedException
     */
    private function resolveBrandAndCategory(G2GService $g2gService, Product $product): array
    {
        $categoryMatch = $this->resolveG2GCategory($product);
        $attempts      = 0;
        $tried         = [];

        // The base lexical pick's own attempt, kept even when not confident --
        // if nothing else in the search scores better, this is exactly what the
        // old single-shot resolver would have returned: a reasonably-identified
        // category with no confident G2G *product* match, which is a listing
        // failure for lookupG2GProductId() to report, not a category one.
        $basePickAttempt = null;

        // Tier 1: a category this exact brand has resolved to before, from our
        // own cached G2G catalogue. Tried first because it costs nothing but a
        // local scan, but never trusted on its own -- a stale or simply wrong
        // historical entry (a bad manual override, once, is enough to leave one)
        // must still fail the same live verification as any other candidate.
        $historyCategory = $this->categoryFromBrandHistory($product);

        if ($historyCategory !== null) {
            // A brand can exist on G2G as more than one kind of listing --
            // gift cards, accounts, subscriptions -- and history alone can't
            // tell them apart; it only knows this brand appeared *somewhere*
            // before. When the base lexical pick is itself confident, it's a
            // reliable enough local signal of what *kind* of product this is
            // to sanity-check the history hint against: if the hint's own
            // category name shares not one taxonomy word with the product's
            // own classification, it's almost certainly a different kind of
            // listing (a real "Accounts" hit for a gift card, not a stale or
            // wrong one) and is skipped in favour of Tier 2/3 below.
            //
            // Left ungated when the base pick isn't confident -- exactly the
            // shape of a product whose own category words don't lexically
            // match its real G2G category at all (Free Fire/Mobile Legends
            // under "Top Up", found only by the broader search below). There
            // is no reliable local signal to second-guess history with in
            // that case, since the base pick would score the *same* history
            // hint at zero too.
            $historyTypeCompatible = ! $categoryMatch['confident']
                || $this->tokenOverlapScore(
                    $this->categorySignalTokens($product),
                    $this->tokenize($historyCategory->category_name)
                ) > 0.0;

            if ($historyTypeCompatible) {
                $attempt = $this->tryCategoryCandidate($g2gService, $product, $historyCategory, $tried);
                $attempts++;

                if ($attempt['confident']) {
                    return $attempt;
                }
            }
        }

        // Tier 2 + 3 share one list and one budget: lexically ranked real
        // categories (siblings of a scoring category included, even at zero
        // score of their own) first, then whatever's left, ordered to prefer
        // services with existing G2G activity over completely uncharted ones.
        // A product that matches on the first or second try -- the common case,
        // including Amazon -- never reaches the far end of this list at all.
        foreach ($this->rankedCategoryCandidates($product) as $candidate) {
            if ($attempts >= self::MAX_CATEGORY_ATTEMPTS) {
                break;
            }

            if (isset($tried[$candidate->category_id])) {
                continue;
            }

            if (! $this->isCategoryTypeCompatible($product, $candidate)) {
                continue;
            }

            $attempt = $this->tryCategoryCandidate($g2gService, $product, $candidate, $tried);
            $attempts++;

            if ($attempt['confident']) {
                return $attempt;
            }

            if ($basePickAttempt === null
                && $categoryMatch['category'] !== null
                && $candidate->category_id === $categoryMatch['category']->category_id
            ) {
                $basePickAttempt = $attempt;
            }
        }

        if ($categoryMatch['confident'] && $basePickAttempt !== null) {
            return $basePickAttempt;
        }

        throw new CategoryUnresolvedException(
            $product->category,
            $categoryMatch['category']?->category_name,
            $categoryMatch['score']
        );
    }

    /**
     * Resolve one candidate category's own scoped brand and check quietly
     * whether it actually has a confident match for $product -- no persistence,
     * no review-queue writes. Those belong only to whichever category
     * resolveBrandAndCategory() ends up accepting, not to every candidate
     * considered on the way there; lookupG2GProductId() still does that
     * bookkeeping exactly once, for the winner.
     *
     * Always returns the attempt, never null -- 'confident' says whether it
     * actually won. resolveBrandAndCategory() keeps the base lexical pick's own
     * (possibly unconfident) attempt so it can still fall back to that category
     * exactly as before if nothing scores better, without searching it twice.
     *
     * @param  array<string, bool>  $tried  category_id => true, updated in place
     */
    private function tryCategoryCandidate(
        G2GService $g2gService,
        Product $product,
        G2GCategory $candidate,
        array &$tried
    ): array {
        $tried[$candidate->category_id] = true;

        $serviceId = $candidate->service_id;

        // Same reasoning as before: a brand id only means something within the
        // service it was listed under, so this is scoped to the candidate's own
        // service, never a same-named brand cached under a different one.
        //
        // A blank brand_slug must not run a lookup at all -- comparing '' against
        // every brand name would match every row and hand back an arbitrary one,
        // silently scoping the whole search to the wrong brand.
        //
        // Matched in PHP rather than a SQL LIKE: our own brand_slug and G2G's own
        // brand_name spell a multi-word brand differently ("freefire" vs "Free
        // Fire") often enough that a raw substring test misses a brand that is
        // genuinely cached, correctly, under that exact service -- confirmed live
        // for Free Fire, where "Free Fire" sat right there in g2g_brands and
        // never matched. brandComparisonKey() collapses both sides to the same
        // lowercase, separator-free form first, so the two agree regardless of
        // which side happens to keep a space.
        $matchedBrand = null;
        $matcher      = new G2GProductMatcher();

        $publisherWasExactMatch = false;

        if (trim((string) $product->brand_slug) !== '') {
            // A bare instance, not app(G2GProductMatcher::class): normalizeBrand()
            // is pure string parsing with nothing to fake in a test, unlike
            // match() itself (called below through the container, where tests do
            // stub it) -- going through the container here would mean any test
            // that mocks only match() breaks on this too. Same reasoning as
            // categoryFromBrandHistory()'s own bare instance above.
            $localBrandText = (string) $product->brand_slug;

            $matchedBrand = $this->bestBrandDiscoveryMatch(
                $matcher,
                $localBrandText,
                G2GBrand::where('service_id', $serviceId)->get(['brand_id', 'brand_name']),
                $publisherWasExactMatch
            );
        }

        /*
         * A Game Key's brand_slug is its publisher (Product::brand_name for a
         * game deliberately reads the publisher, not the title -- see
         * SyncSupplierCatalogJob's own comment on why). G2G has no notion of
         * "publisher" here: it lists the game's own title as the brand
         * ("No Man's Sky", "7 Days to Die"), so a publisher-scoped lookup
         * above finds nothing for the vast majority of Game Keys, and finds
         * nothing at all when brand_slug is blank.
         *
         * Falls back to the same normalised title identityFor() already
         * computes for a Game Key's own unified_key -- reused as-is, not
         * reparsed -- and searches it the exact same way the publisher
         * lookup above does. This only changes which brand_id narrows
         * searchOneCategory()'s search; it never selects a product or
         * attribute by itself, and every existing G2GProductMatcher
         * confidence/review rule below still applies unchanged.
         *
         * Also runs -- and, if it finds a qualifying candidate, is
         * preferred over the publisher result -- when the publisher
         * lookup above DID find something, but only through token
         * coverage/containment rather than exact collapsed-key
         * equality. Confirmed live as a real defect ("Atari" fully
         * contained in the entirely unrelated "Atari Vault", a specific
         * compilation product, while the actual correct brand --
         * "RollerCoaster Tycoon 2: Triple Thrill Pack PC - Steam" -- sat
         * unused in the very same local cache): a publisher name is a
         * one-to-many signal for this category (one company, many
         * unrelated games), so a coverage-based publisher match is
         * comparatively weak evidence next to a title match, which
         * identifies this specific game directly. An EXACT publisher
         * match ("hellogames" == "hellogames") is not weakened by this at
         * all -- the whole collapsed string agreeing is strong, specific
         * evidence regardless of category, so it keeps winning
         * unconditionally, exactly as before. If the title fallback finds
         * nothing either, the coverage-based publisher result is kept as
         * the fallback of last resort, not discarded.
         */
        if ($product->store_category === StoreCategory::GAME_KEYS
            && ($matchedBrand === null || ! $publisherWasExactMatch)
        ) {
            $localTitleText = Product::normaliseTitle(
                $product->name, $product->platform, $product->region_code
            );

            // Only ever consulted as a tiebreaker between otherwise-equal
            // title candidates (see bestBrandDiscoveryMatch()'s own
            // docblock) -- Game-Key scoped, since $product->platform means
            // nothing for a non-Game-Key brand lookup.
            $titleWasExactMatch = false;
            $titlePlatformKey   = $this->normalizeGameKeyPlatformKey((string) $product->platform);

            $titleMatch = $this->bestBrandDiscoveryMatch(
                $matcher,
                $localTitleText,
                G2GBrand::where('service_id', $serviceId)->get(['brand_id', 'brand_name']),
                $titleWasExactMatch,
                $titlePlatformKey
            );

            if ($titleMatch !== null) {
                $matchedBrand = $titleMatch;
            }
        }

        $brandId = $matchedBrand->brand_id ?? null;

        $productList = $this->searchOneCategory($g2gService, $product, $candidate, $brandId);
        $matchResult = empty($productList) ? null : app(G2GProductMatcher::class)->match($product, $productList);

        // Both the exact candidates checked and the match computed from them
        // are carried through rather than redone: lookupG2GProductId() uses
        // them directly for whichever category resolveBrandAndCategory() ends
        // up accepting, so it is never searched or scored a second time to
        // actually use it.
        return [
            'category_id' => $candidate->category_id,
            'service_id'  => $serviceId,
            'brand_id'    => $brandId,
            'candidates'  => $productList,
            'match'       => $matchResult,
            'confident'   => $matchResult['confident'] ?? false,
        ];
    }

    /**
     * A brand identity key for comparing our own brand_slug against G2G's own
     * brand_name -- lowercase, alphanumeric only, every separator (space,
     * hyphen, punctuation) removed entirely. Reuses
     * G2GProductMatcher::normalizeBrand() first so ordinary noise words agree
     * the same way brand scoring already treats them, then collapses
     * whatever text is left to a bare key. "Free Fire" and "freefire" must
     * resolve to the same identity regardless of which side happens to keep
     * the space -- neither spelling is more correct than the other, and
     * nothing here is specific to any one brand.
     */
    private function brandComparisonKey(G2GProductMatcher $matcher, string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($matcher->normalizeBrand($value))) ?? '';
    }

    /**
     * Brand discovery: the best-matching candidate in $candidates for
     * $local (our own brand_slug, or a Game Key's normalised title) --
     * never the final listing decision, only which brand_id (if any)
     * scopes the live search that follows.
     *
     * Scans every candidate rather than stopping at the first one that
     * merely clears the floor (Eloquent's own row order is arbitrary, not
     * a quality signal -- confirmed live for #3991 "Sleeping Dogs
     * Definitive Edition", where the correct brand, coverage 1.0, sat
     * later in the same result set than eight unrelated "...Definitive
     * Edition" titles each coincidentally tied at the 0.5 floor; the old
     * first-match logic returned whichever of those wrong candidates the
     * database happened to list first).
     *
     * Exact collapsed-key equality (brandComparisonKey()) is checked
     * first and returns immediately on a hit -- this is what "freefire"
     * vs "Free Fire" needs, with no token logic involved at all. Otherwise
     * every candidate's shared-token coverage is computed (see
     * sharedMeaningfulTokens()), candidates that clear neither the plain
     * local-coverage floor nor full remote containment are discarded, and
     * the single best-ranked candidate wins. A genuine tie (identical tier
     * and score, different candidates) is broken deterministically --
     * first by whether the candidate's own
     * name contains a token matching the product's Game-Key platform
     * (only ever consulted on an otherwise-exact tie, and only for a Game
     * Key -- $platformKey is null for every other caller), then by
     * whichever candidate's own meaningful token count is closest to the
     * local meaningful token count (least unexplained extra decoration),
     * then by the lowest brand_id as a final, fully stable fallback --
     * never by whichever row the database happened to return first.
     *
     * Candidates are ranked in two tiers, full remote containment first:
     * a candidate whose ENTIRE meaningful-token set is shared with local
     * (G2G's own brand name is fully consumed, modulo its own extra
     * decoration -- "Wolfenstein II" inside "wolfenstein ii the new
     * colossus") is preferred over one that merely clears the plain
     * local-coverage floor, regardless of which one has the higher raw
     * coverage score -- confirmed live necessary: "Wolfenstein: The New
     * Order" (a different, wrong game) outscores the correct, short
     * "Wolfenstein II" under local-coverage alone (3/5 vs 2/5), purely by
     * accumulating more shared words against a longer local title. A
     * single-token remote candidate can never qualify through this path
     * (a bare "War" fully "contained" in anything is not evidence of
     * identity, just of being short) -- it must still clear the plain
     * floor like everything else.
     *
     * Before tier/score ranking runs, every qualifying candidate is
     * checked for DOMINANCE: if candidate A's own shared-token set is a
     * strict subset of candidate B's shared-token set (B explains
     * everything A does, plus more), A is dropped from contention
     * entirely, regardless of tier. Confirmed live necessary: a generic
     * umbrella brand ("The Sims 4", shared = {the, sims}) reached tier 1
     * (trivially, by being short) ahead of the correct, more specific
     * "The Sims 4: Discover University DLC PC - Origin" (shared = {the,
     * sims, discover, university} -- a strict superset -- but tier 2,
     * since it also carries its own extra decoration), even though the
     * specific candidate explains strictly more of the local title and
     * is never wrong to prefer. This only ever removes an
     * already-qualifying candidate; it can never let a candidate that
     * failed to qualify on its own merits back in, and it never fires
     * between two candidates whose shared sets merely overlap without
     * one fully containing the other (Wolfenstein II vs Wolfenstein: The
     * New Order share only "wolfenstein" in common -- neither set
     * contains the other -- so dominance never applies there and the
     * tier system above still decides it).
     */
    private function bestBrandDiscoveryMatch(
        G2GProductMatcher $matcher,
        string $local,
        \Illuminate\Support\Collection $candidates,
        bool &$wasExactMatch = false,
        ?string $platformKey = null
    ): ?object {
        $wasExactMatch = false;

        if (trim($local) === '') {
            return null;
        }

        $localKey    = $this->brandComparisonKey($matcher, $local);
        $localNumber = $this->trailingNumber($local);
        $localTokens = $this->meaningfulBrandTokens($matcher, $local);

        $localMeaningfulCount = count($localTokens);
        $requiredCoverage     = $localMeaningfulCount <= self::SHORT_LOCAL_TOKEN_LIMIT
            ? 1.0
            : self::MIN_LOCAL_TOKEN_COVERAGE;

        $qualifying = [];

        foreach ($candidates as $candidate) {
            $candidateName = (string) $candidate->brand_name;

            /*
             * Disqualified outright, before either comparison below ever
             * runs: a number is a stronger identity signal than any word
             * overlap, and normalizeBrand() strips it as "noise" before
             * either comparison sees it -- which is exactly how "Wreckfest"
             * (local, no number) and G2G's own "Wreckfest 2" (a real,
             * separately-sold sequel) collapsed to the textually identical
             * "wreckfest" and matched at the EXACT-KEY step with no floor
             * to fail at all. Rejected only in this direction: the
             * candidate states a number local doesn't, or the two state
             * different numbers. The reverse -- local states a number the
             * candidate doesn't ("Yakuza 0" vs G2G's bare "Yakuza") -- is
             * deliberately allowed through: confirmed live, "Yakuza" is
             * the correct, real franchise brand whose own attribute
             * structure (a "_Series" group) lists "Yakuza 0" as one of
             * several numbered entries, resolved one stage later, not
             * here. Disqualifying that direction too would have made the
             * correct brand unreachable.
             */
            $candidateNumber = $this->trailingNumber($candidateName);

            if ($candidateNumber !== null && $candidateNumber !== $localNumber) {
                continue;
            }

            if ($localKey !== '' && $localKey === $this->brandComparisonKey($matcher, $candidateName)) {
                $wasExactMatch = true;

                return $candidate;
            }

            $remoteTokens = $this->meaningfulBrandTokens($matcher, $candidateName);
            $shared       = $this->sharedMeaningfulTokens($localTokens, $remoteTokens);

            if (empty($localTokens) || empty($remoteTokens) || empty($shared)) {
                continue;
            }

            $localCoverage           = count($shared) / count($localTokens);
            $remoteCoverage          = count($shared) / count($remoteTokens);
            // count(shared) === count(remoteTokens), not a float-equality
            // check against 1.0 -- PHP's `/` returns an int, not a float,
            // when it divides evenly (2/2 is int(1)), so `$remoteCoverage
            // === 1.0` silently never matches.
            $isFullRemoteContainment = count($shared) === count($remoteTokens) && count($remoteTokens) >= 2;

            if (! $isFullRemoteContainment && $localCoverage < $requiredCoverage) {
                continue;
            }

            $qualifying[] = [
                'candidate'     => $candidate,
                'candidateName' => $candidateName,
                'shared'        => $shared,
                'tier'          => $isFullRemoteContainment ? 1 : 2,
                'score'         => $localCoverage,
                'remoteCount'   => count($remoteTokens),
            ];
        }

        $survivors = array_values(array_filter($qualifying, function ($item) use ($qualifying) {
            foreach ($qualifying as $other) {
                if ($other === $item) {
                    continue;
                }

                if (count($item['shared']) < count($other['shared'])
                    && empty(array_diff($item['shared'], $other['shared']))
                ) {
                    return false;
                }
            }

            return true;
        }));

        $best         = null;
        $bestTier     = PHP_INT_MAX; // 1 = full remote containment, 2 = plain local coverage
        $bestScore    = -1.0;
        $bestPlatform = false;
        $bestGap      = PHP_INT_MAX;

        foreach ($survivors as $item) {
            $candidate     = $item['candidate'];
            $candidateName = $item['candidateName'];
            $tier          = $item['tier'];
            $score         = $item['score'];

            $platformMatches = $platformKey !== null
                && $platformKey !== ''
                && $this->attributeNameHasPlatformToken($candidateName, $platformKey);

            $gap = abs($localMeaningfulCount - $item['remoteCount']);

            $better = $tier < $bestTier
                || ($tier === $bestTier && $score > $bestScore)
                || ($tier === $bestTier && $score === $bestScore && $platformMatches && ! $bestPlatform)
                || ($tier === $bestTier && $score === $bestScore && $platformMatches === $bestPlatform && (
                    $gap < $bestGap
                    || ($gap === $bestGap && $best !== null && (string) $candidate->brand_id < (string) $best->brand_id)
                ));

            if ($better) {
                $best         = $candidate;
                $bestTier     = $tier;
                $bestScore    = $score;
                $bestPlatform = $platformMatches;
                $bestGap      = $gap;
            }
        }

        return $best;
    }

    /**
     * The last bare number stated in $value, read the same way
     * buildAndStoreOfferAttributes() already reads a product's own
     * denomination -- the last one, not the first, since a name that is
     * itself a number sequence puts a misleading one before the real
     * identity. Null when $value states none at all, which is distinct
     * from "0" -- a title can genuinely state "0".
     */
    private function trailingNumber(string $value): ?string
    {
        preg_match_all('/\b\d+\b/', $value, $matches);

        return $matches[0] ? end($matches[0]) : null;
    }

    /**
     * $value reduced to the tokens that actually carry brand identity --
     * normalizeBrand()'s own tokens, with generic industry/decoration
     * vocabulary (BRAND_DISCOVERY_DECORATION_WORDS) removed. Scoped
     * entirely to brand discovery; G2GProductMatcher::normalizeBrand() and
     * its own NOISE_WORDS are never touched by this.
     */
    private function meaningfulBrandTokens(G2GProductMatcher $matcher, string $value): array
    {
        $tokens = array_values(array_filter(explode(' ', $matcher->normalizeBrand($value))));

        /*
         * Platform words (isPlatformWord()) were tried here too, per the
         * original design, but confirmed to cause a real regression:
         * "playstation" (brand_slug) vs G2G's own "PlayStation Network"
         * strips to nothing on the local side (its only token IS a
         * platform word) while the remote side still has "network" left
         * over, so the two can never share anything -- the same class of
         * problem "Steam Wallet" posed for the remote-brand trailing-strip
         * fix, just unresolvable here by a trailing-only rule since a bare
         * brand_slug has no concept of "trailing". Neither confirmed bug
         * this exclusion targets (Sleeping Dogs/Borderlands) ever involves
         * a shared platform word, so dropping this half of the filter costs
         * nothing real while removing a confirmed false-negative risk.
         */
        return array_values(array_filter(
            $tokens,
            fn ($token) => ! in_array($token, self::BRAND_DISCOVERY_DECORATION_WORDS, true)
                && ! in_array($token, self::BRAND_DISCOVERY_STOPWORDS, true)
        ));
    }

    /**
     * The intersection of two meaningful-token sets, with one further
     * reduction: a shared token that is itself wholly a substring of
     * ANOTHER shared token is dropped, keeping only the longer one. A short
     * word and a longer word that contains it are not two independent
     * pieces of identity evidence once the longer one is already counted --
     * confirmed live for "war" riding along with the already-shared
     * "warhammer" to tip "Total War: Warhammer Call of the Beastmen" over
     * the coverage floor against an unrelated "Warhammer 40,000: Dawn of
     * War" title. This only ever shrinks the shared set, so it can only
     * make a match harder to accept, never easier.
     */
    private function sharedMeaningfulTokens(array $localTokens, array $remoteTokens): array
    {
        $shared = array_values(array_intersect($localTokens, $remoteTokens));

        return array_values(array_filter($shared, function ($token) use ($shared) {
            foreach ($shared as $other) {
                if ($other !== $token && str_contains($other, $token)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * The same three-tier search lookupG2GProductId() runs (service+brand, then
     * brand+category, then category alone) for one candidate category, without
     * finalizing anything -- shared by the quiet verification above and by
     * lookupG2GProductId() itself, so a category is always searched the exact
     * same way whether it is being tried or already accepted.
     *
     * The category-alone tier is also a Game-Key-only PLATFORM widening, not
     * only the original "nothing found yet" fallback: a brand-scoped search
     * can find candidates that are all the wrong platform (confirmed live for
     * "King of Seas (Xbox One) - Xbox Live Key - EUROPE", whose only cached
     * G2G brand is "King of Seas PC - Steam" -- the brand-scoped tier finds
     * it, but it can never confidently match an Xbox product, and the
     * category-wide tier used to never even run because the brand-scoped
     * list wasn't empty). Widening here never accepts a wrong-platform
     * candidate itself -- G2GProductMatcher::match() still makes that
     * decision, completely unchanged, against whatever this hands it; it
     * only gives a platform-correct sibling brand/product a chance to be
     * found at all, in case brand enumeration's own 1,000-brand-per-service
     * cap (see ProcessG2GBrandsSync) never surfaced it. Gated on
     * store_category so no other category ever runs this extra search, and
     * a product with no usable platform value (normalizeGameKeyPlatformKey()
     * returns '') is left exactly as before -- there is no platform to widen
     * for.
     */
    private function searchOneCategory(
        G2GService $g2gService,
        Product $product,
        G2GCategory $candidate,
        ?string $brandId
    ): array {
        $serviceId    = $candidate->service_id ?? '';
        $categoryId   = $candidate->category_id ?? '';
        $queryBrandId = $brandId ?? '';

        $productList = [];

        if (! empty($serviceId) && ! empty($queryBrandId)) {
            $productList = $this->searchG2GProductsPaginated($g2gService, $product, $serviceId, $queryBrandId, '');
        }

        if (empty($productList) && ! empty($categoryId) && ! empty($queryBrandId)) {
            $productList = $this->searchG2GProductsPaginated($g2gService, $product, '', $queryBrandId, $categoryId);
        }

        $needsCategoryWideSearch = empty($productList)
            || ($product->store_category === StoreCategory::GAME_KEYS
                && ! $this->gameKeyCandidatesHavePlatformMatch($product, $productList));

        if ($needsCategoryWideSearch && ! empty($categoryId)) {
            $categoryOnlyList = $this->searchG2GProductsPaginated(
                $g2gService, $product, '', '', $categoryId, $this->categoryOnlySearchPageBudget($product)
            );

            $productList = empty($productList)
                ? $categoryOnlyList
                : $this->dedupeCandidatesByProductId(array_merge($productList, $categoryOnlyList));
        }

        return $productList;
    }

    /**
     * Whether $candidates already contain at least one candidate that is not
     * PROVABLY the wrong platform -- used only to decide whether
     * searchOneCategory()'s category-wide tier should still run even though
     * a brand-scoped search already found candidates. Never used to select
     * or reject a specific candidate itself; G2GProductMatcher::match()
     * alone decides that, against whatever candidate list this widens to.
     *
     * A candidate counts as acceptable here in either of two cases: its own
     * name states a token matching $product's platform (direct evidence),
     * OR its name states no recognised platform token at all (no evidence
     * either way -- not a contradiction, so not grounds to widen). Only a
     * candidate list where EVERY entry explicitly states a DIFFERENT
     * platform is treated as needing a wider search. Confirmed necessary:
     * G2G's own cached brand/product names routinely state no platform at
     * all ("No Man's Sky"), and widening for those too would fire the
     * category-wide search for every ordinary Game Key already matching
     * confidently, not just a genuine cross-platform mismatch.
     *
     * Reuses normalizeGameKeyPlatformKey()/attributeNameHasPlatformToken() as
     * -is -- the exact same canonical-key/alias logic already relied on for
     * brand-discovery tiebreaking and attribute platform matching -- so a
     * product with no usable platform value is treated as having nothing to
     * check against (returns true: no widening, same as before this fix).
     */
    private function gameKeyCandidatesHavePlatformMatch(Product $product, array $candidates): bool
    {
        $platformKey = $this->normalizeGameKeyPlatformKey((string) $product->platform);

        if ($platformKey === '') {
            return true;
        }

        foreach ($candidates as $candidate) {
            $name = (string) ($candidate['product_name'] ?? '');

            if ($name === '') {
                continue;
            }

            if ($this->attributeNameHasPlatformToken($name, $platformKey)) {
                return true;
            }

            if (! $this->attributeNameStatesAnyRecognizedPlatform($name)) {
                return true;
            }
        }

        return false;
    }

    /** Whether $name's own tokens mention any platform word at all, in either direction -- see gameKeyCandidatesHavePlatformMatch()'s own docblock. */
    private function attributeNameStatesAnyRecognizedPlatform(string $name): bool
    {
        $tokens = preg_split('/[^a-z0-9]+/i', strtolower($name)) ?: [];

        return array_intersect(self::GAME_KEY_RECOGNIZED_PLATFORM_TOKENS, $tokens) !== [];
    }

    /**
     * Collapse $candidates to one entry per product_id, keeping the first
     * occurrence -- guards G2GProductMatcher::match()'s own ambiguity/tie
     * detector from seeing the same G2G product twice (once from a
     * brand-scoped search, once from searchOneCategory()'s category-wide
     * widening) and mistaking the duplicate for a second, genuinely
     * competing candidate.
     */
    private function dedupeCandidatesByProductId(array $candidates): array
    {
        $seen   = [];
        $result = [];

        foreach ($candidates as $candidate) {
            $id = (string) ($candidate['product_id'] ?? '');

            if ($id !== '' && isset($seen[$id])) {
                continue;
            }

            if ($id !== '') {
                $seen[$id] = true;
            }

            $result[] = $candidate;
        }

        return $result;
    }

    /**
     * The category-alone tier's page budget for $product -- the higher,
     * Game-Keys-only limit when it applies, the original budget for every
     * other category/store_category. See MAX_CATEGORY_ONLY_SEARCH_PAGES_GAME_KEYS's
     * own docblock for why Game Keys need more room here specifically.
     */
    private function categoryOnlySearchPageBudget(Product $product): int
    {
        return $product->store_category === StoreCategory::GAME_KEYS
            ? self::MAX_CATEGORY_ONLY_SEARCH_PAGES_GAME_KEYS
            : self::MAX_CATEGORY_ONLY_SEARCH_PAGES;
    }

    /**
     * A category this exact brand has resolved to before, read from our own
     * cached G2G catalogue -- a hint to verify, never an answer to trust.
     *
     * G2GProduct.category_id is usually blank (only this job's own successful
     * resolutions ever fill it in; the bulk catalogue sync does not), so this
     * reads G2G's own taxonomy label instead: product_name always carries it as
     * the first segment ("Top Up > Free Fire > TH"), and G2GProductMatcher
     * already knows how to read a brand off that same string -- reused here
     * rather than re-parsing it a second way.
     */
    private function categoryFromBrandHistory(Product $product): ?G2GCategory
    {
        // A bare instance, not app(G2GProductMatcher::class): parseLocalProduct()
        // and parseG2GProductName() are pure string parsing with nothing to fake
        // in a test, unlike match() itself (called elsewhere in this job through
        // the container, where tests do stub it) -- going through the container
        // here would mean any test that mocks only match() breaks on these too.
        $matcher     = new G2GProductMatcher();
        $localBrand  = $matcher->parseLocalProduct($product)['brand'];

        if ($localBrand === '') {
            return null;
        }

        foreach (
            G2GProduct::whereNotNull('product_name')
                ->where('product_name', '!=', '')
                ->whereNotNull('service_id')
                ->where('service_id', '!=', '')
                ->select(['product_name', 'service_id'])
                ->cursor() as $historic
        ) {
            $remote = $matcher->parseG2GProductName((string) $historic->product_name);

            if ($remote['brand'] === '' || $remote['brand'] !== $localBrand) {
                continue;
            }

            $taxonomyLabel = trim(explode('>', (string) $historic->product_name)[0] ?? '');

            if ($taxonomyLabel === '') {
                continue;
            }

            $category = G2GCategory::where('service_id', $historic->service_id)
                ->where('category_name', $taxonomyLabel)
                ->where('category_id', 'NOT LIKE', 'virtual_%')
                ->first();

            if ($category !== null) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Every real (non-virtual) category worth attempting for $product, ordered
     * rather than reduced to one winner:
     *
     * 1. Lexical score, same scoring resolveG2GCategory() uses -- descending.
     * 2. How many G2GProduct rows are cached directly under that exact
     *    category_id -- descending. Lexical score alone cannot separate two
     *    categories that share the same name (G2G's own taxonomy has more
     *    than one "Digital Pins"/"Top Up" row under different, often stale,
     *    parents -- a pre-existing data quality artifact, not touched here),
     *    since they score identically; this is what stops the search budget
     *    being spent on an empty duplicate before ever reaching the one that
     *    actually has the product, generically, for any category name and any
     *    product -- nothing here is keyed to a specific brand or category.
     * 3. Every sibling (same parent_id) of a category placed in the list is
     *    added alongside it, even at zero score of its own -- what makes
     *    "eGift Cards" reachable purely because "Retail Gift Cards" scored
     *    well, with no wording of "eGift Cards" itself required to match.
     * 4. Among remaining ties (most often every category that scores exactly
     *    zero AND has no cached products of its own, which covers a wholly
     *    different-worded branch like "Games" -> "Top Up"), prefer a category
     *    whose service already has any cached G2GProduct activity at all -- a
     *    coarser, service-level fallback signal for when the category-level
     *    one above has nothing to go on either.
     *
     * The caller bounds how far down this list it actually goes
     * (MAX_CATEGORY_ATTEMPTS) -- this method only orders the full set.
     */
    private function rankedCategoryCandidates(Product $product): \Illuminate\Support\Collection
    {
        $tokens     = $this->categorySignalTokens($product);
        $categories = G2GCategory::where('category_id', 'NOT LIKE', 'virtual_%')->get();

        if ($categories->isEmpty()) {
            return collect();
        }

        $servicesWithHistory = G2GProduct::whereNotNull('service_id')
            ->where('service_id', '!=', '')
            ->select('service_id')
            ->distinct()
            ->pluck('service_id')
            ->flip();

        $productCountsByCategory = G2GProduct::whereNotNull('category_id')
            ->where('category_id', '!=', '')
            ->selectRaw('category_id, count(*) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id');

        // Same name, same service, more than one row: a genuine duplicate left
        // by G2G's own taxonomy being rebuilt under a new (often stale) virtual
        // parent over time -- not two different categories that happen to share
        // a label (those differ by service_id and are left alone). Sibling
        // expansion below drags a category's whole group in together the
        // instant the first member of that group is placed, ignoring each
        // sibling's own product count -- so an empty duplicate can still ride
        // in ahead of a populated one of the same name purely because its
        // *group* happened to sort first. Collapsing duplicates down to their
        // best-stocked representative before scoring removes the empty one
        // from the pool entirely, so it can never absorb a search attempt (or
        // a sibling-expansion slot) that the populated duplicate needed.
        $categories = $categories
            ->groupBy(fn (G2GCategory $category) => $category->category_name.'|'.$category->service_id)
            ->map(fn ($duplicates) => $duplicates->sortByDesc(
                fn (G2GCategory $category) => $productCountsByCategory[$category->category_id] ?? 0
            )->first())
            ->values();

        $scored = $categories->map(function (G2GCategory $category) use ($tokens, $servicesWithHistory, $productCountsByCategory) {
            return [
                'category'     => $category,
                'score'        => $tokens === [] ? 0.0 : $this->tokenOverlapScore($tokens, $this->tokenize($category->category_name)),
                'productCount' => (int) ($productCountsByCategory[$category->category_id] ?? 0),
                'hasHistory'   => $servicesWithHistory->has($category->service_id),
            ];
        })->sort(function ($a, $b) {
            return $b['score'] <=> $a['score']
                ?: $b['productCount'] <=> $a['productCount']
                ?: $b['hasHistory'] <=> $a['hasHistory'];
        })->values();

        foreach ($scored as $entry) {
            Log::debug(sprintf(
                '[G2G CATEGORY RANK] %s | %s | score=%.2f | cached_products=%d',
                $entry['category']->category_id,
                $entry['category']->category_name,
                $entry['score'],
                $entry['productCount']
            ));
        }

        $ranked = collect();
        $seen   = [];

        foreach ($scored as $entry) {
            $category = $entry['category'];

            if (isset($seen[$category->category_id])) {
                continue;
            }

            $ranked->push($category);
            $seen[$category->category_id] = true;

            if ($category->parent_id === null) {
                continue;
            }

            // Structural expansion: every sibling under the same parent rides
            // along immediately, whatever its own score -- this is what
            // reaches "eGift Cards" as soon as "Retail Gift Cards" is placed,
            // without either needing brand awareness.
            foreach ($categories->where('parent_id', $category->parent_id) as $sibling) {
                if (isset($seen[$sibling->category_id])) {
                    continue;
                }

                $ranked->push($sibling);
                $seen[$sibling->category_id] = true;
            }
        }

        return $ranked;
    }

    /**
     * Walk G2G's catalog (service+brand, then brand+category, then category alone)
     * and score the candidates through the matcher. Extracted for the same reason
     * as resolveBrandAndCategory(): the stale-id recovery in handle() needs to run
     * this exact lookup a second time, against a mapping that just had its dead id
     * cleared, rather than duplicating the three-tier query fallback.
     */
    private function lookupG2GProductId(
        G2GService $g2gService,
        Product $product,
        ?string $serviceId,
        ?string $categoryId,
        ?string $brandId,
        ?array $preFetchedCandidates = null,
        ?array $preComputedMatch = null
    ): ?string {
        $queryServiceId  = $serviceId ?? '';
        $queryCategoryId = $categoryId ?? '';
        $queryBrandId    = $brandId ?? '';

        // resolveBrandAndCategory() already searched and confirmed this exact
        // category/service/brand combination while choosing it -- reusing that
        // result here is what keeps a resolved category to a single search
        // instead of one to verify it and a second, identical one to use it.
        $productList = $preFetchedCandidates ?? [];
        $usedPreFetchedCandidates = ! empty($productList);

        if (empty($productList) && ! empty($queryServiceId) && ! empty($queryBrandId)) {
            $productList = $this->searchG2GProductsPaginated($g2gService, $product, $queryServiceId, $queryBrandId, '');
        }

        if (empty($productList) && ! empty($queryCategoryId) && ! empty($queryBrandId)) {
            $productList = $this->searchG2GProductsPaginated($g2gService, $product, '', $queryBrandId, $queryCategoryId);
        }

        if (empty($productList) && ! empty($queryCategoryId)) {
            $productList = $this->searchG2GProductsPaginated(
                $g2gService, $product, '', '', $queryCategoryId, $this->categoryOnlySearchPageBudget($product)
            );
        }

        // The pre-computed match result is only valid alongside the exact
        // candidate list it was computed from -- if that list turned out empty
        // and a tier above re-searched instead, the match must be recomputed
        // against whatever was actually found this time.
        $selectedProd = $this->resolveG2GProduct(
            $product,
            $productList,
            $usedPreFetchedCandidates ? $preComputedMatch : null
        );

        if (! $selectedProd) {
            return null;
        }

        $g2gProductId = $selectedProd['product_id'] ?? null;

        // The candidate G2G actually matched carries its own brand_id straight from
        // /v2/products, which has no per-service cap -- unlike the locally cached
        // $brandId, resolved via /v2/brands, which G2G stops enumerating at 1,000
        // per service. A brand past that cap (Amazon under "Retail Gift Cards" was
        // one) never gets a cached row, so $brandId is null even though the exact
        // brand_id was sitting on the matched candidate the whole time. Falling back
        // to $brandId only covers the (equally real) case where the candidate itself
        // doesn't carry one.
        $resolvedBrandId = ! empty($selectedProd['brand_id']) ? $selectedProd['brand_id'] : $brandId;

        G2GProduct::updateOrCreate(
            ['product_id' => $g2gProductId],
            [
                'service_id'   => $serviceId,
                'brand_id'     => $resolvedBrandId,
                'category_id'  => $categoryId,
                'product_name' => $selectedProd['product_name'] ?? 'Unknown Product',
            ]
        );

        return $g2gProductId;
    }

    /**
     * Search one tier (service+brand, brand+category, or category alone) across as
     * many pages of /v2/products as it takes, following `payload.after` the same
     * way a human clicking "next" would.
     *
     * Candidates accumulate across pages rather than being matched page by page, so
     * the matcher's ambiguity/tie detection still sees everything fetched so far --
     * exactly what it saw when a tier was always a single page. Pagination stops as
     * soon as: the fetched candidates already contain a confident match (no reason
     * to keep paginating a possibly huge category once one is found), a page comes
     * back with nothing further to fetch, or MAX_PRODUCT_SEARCH_PAGES is reached.
     *
     * The in-loop confidence check only runs when there is actually another page to
     * decide about -- the common single-page case (including every existing G2G
     * test's mocked response, which has no `after`) never calls the matcher here at
     * all, leaving resolveG2GProduct() as the one place that happens, same as
     * before this method existed.
     *
     * $maxPages defaults to MAX_PRODUCT_SEARCH_PAGES (the brand-scoped bound);
     * callers searching the category-alone tier pass MAX_CATEGORY_ONLY_SEARCH_PAGES
     * explicitly instead, since that tier's much larger candidate pool is the one
     * actually near the smaller bound.
     */
    private function searchG2GProductsPaginated(
        G2GService $g2gService,
        Product $product,
        string $serviceId,
        string $brandId,
        string $categoryId,
        int $maxPages = self::MAX_PRODUCT_SEARCH_PAGES
    ): array {
        $candidates = [];
        $after      = null;

        for ($page = 0; $page < $maxPages; $page++) {
            // Omitting `after` entirely (rather than passing it as null) on the
            // first page keeps this call identical in shape to the single call
            // every tier made before pagination existed.
            $response = $after === null
                ? $g2gService->products($serviceId, $brandId, $categoryId, priority: true)
                : $g2gService->products($serviceId, $brandId, $categoryId, priority: true, after: $after);
            $pageList = $response['payload']['product_list'] ?? [];

            if (empty($pageList)) {
                break;
            }

            $candidates = array_merge($candidates, $pageList);

            $nextAfter = $response['payload']['after'] ?? null;

            // Nothing further to fetch, or G2G handed back the same cursor -- either
            // way this was the last page, so stop without spending a matcher call on
            // a decision the caller's own resolveG2GProduct() will make anyway.
            if (empty($nextAfter) || $nextAfter === $after) {
                break;
            }

            if (app(G2GProductMatcher::class)->match($product, $candidates)['confident']) {
                break;
            }

            $after = $nextAfter;
        }

        return $candidates;
    }

    /**
     * Fetch live attributes for $g2gProductId and upsert the G2G offer.
     *
     * Extracted so handle() can call it a second time, against a freshly matched
     * product id, after catching a G2GProductNotFoundException on the first
     * attempt -- without duplicating the attribute-fetch/payload-build/upsert
     * sequence for that retry.
     *
     * @return array{0: string, 1: int} [$returnedOfferId, $apiQty]
     *
     * @throws G2GProductNotFoundException when $g2gProductId no longer exists on G2G.
     */
    private function pushG2GOffer(
        G2GService $g2gService,
        Product $product,
        G2GProductMapping $mapping,
        string $g2gProductId,
        float $finalG2GPrice,
        string $listCurrency,
        string $offerDescription
    ): array {
        $liveAttributesResponse = $g2gService->productAttributes($g2gProductId, priority: true);
        $offerAttributes = $this->buildAndStoreOfferAttributes(
            $liveAttributesResponse,
            $g2gProductId,
            $product,
            MarketplaceProductOverride::forMarketplace(self::MARKETPLACE)
                ->where('product_id', $product->id)
                ->first()
        );

        // The quantity actually advertised to G2G, sourced from the supplier
        // offer a purchase would use -- same reasoning as sourcedCost(): the
        // stored product flags go stale, the live offer is the truth. `100`
        // is a stand-in only for a supplier that reports availability as a
        // yes/no (codes generated on demand) rather than a countable number.
        $bestOffer = $product->bestOffer();
        $apiQty = match (true) {
            $bestOffer === null                 => 0,
            $bestOffer->stock_quantity !== null  => max(0, $bestOffer->stock_quantity),
            default                              => 100,
        };

        $payload = [
            'product_id'               => (string) trim($g2gProductId),
            'offer_attributes'         => $offerAttributes,
            'unit_price'               => (float) $finalG2GPrice,
            'min_qty'                  => 1,
            'api_qty'                  => $apiQty,
            'low_stock_alert_qty'      => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'delivery_method_ids'      => $this->extractDeliveryMethods($liveAttributesResponse),
            'description'              => $offerDescription,
        ];

        if (empty($mapping->g2g_offer_id)) {
            $payload['currency'] = strtoupper($listCurrency);
        }

        try {
            $response = $g2gService->upsertOffer($payload, $mapping->g2g_offer_id, priority: true);
        } catch (G2GOfferNotFoundException $e) {
            // upsertOffer() already distinguishes a dead offer id from a dead
            // product id -- nothing to translate here, just let handle() see it
            // as what it is instead of it falling into the generic catch below.
            throw $e;
        } catch (\Exception $e) {
            // Everything else that isn't a stale offer id: a 404 here is a stale
            // product id (or a bad reference elsewhere in the payload), so it
            // needs to reach handle()'s product-id recovery catch the same way.
            if (str_contains($e->getMessage(), '(Status: 404)')) {
                throw new G2GProductNotFoundException($g2gProductId);
            }

            throw $e;
        }

        if (! isset($response['payload']['offer_id'])) {
            throw new \Exception('Invalid API response structure during offer upsert: ' . json_encode($response));
        }

        return [$response['payload']['offer_id'], $apiQty];
    }

    private function resolveG2GProduct(Product $product, array $candidates, ?array $preComputedMatch = null): ?array
    {
        $override = MarketplaceProductOverride::forMarketplace(self::MARKETPLACE)
            ->where('product_id', $product->id)
            ->first();

        // Only a *pinned* override (a real g2g_product_id) is a match to honour
        // here. MatchReviewController also saves an override with no product id
        // at all -- a search-term-only match ("on the marketplaces that match on
        // text, by giving a search term instead") or a price-only one -- and this
        // used to treat that the same as a pin, falling through to the line below
        // with $override->g2g_product_id null. lookupG2GProductId() then wrote
        // that straight into g2g_products.product_id (NOT NULL), crashing the
        // sync with SQLSTATE[23000]. G2A's own resolver (pinnedG2AProductId())
        // already gates on exactly this.
        if ($override && ! empty($override->g2g_product_id)) {
            Log::info("[MATCH] Manual override for '{$product->name}' -> {$override->g2g_product_id}");
            $this->clearReview($product);

            // Prefer the live entry so downstream code sees current catalog fields,
            // but honour the override even when the candidate list lacks it — that
            // absence is often exactly why an operator pinned it by hand. On G2G it
            // is the usual case rather than the exception: brands past the
            // thousand-per-service listing cap never appear as candidates at all.
            foreach ($candidates as $candidate) {
                if (($candidate['product_id'] ?? null) === $override->g2g_product_id) {
                    return $this->applyLocks($candidate, $override);
                }
            }

            return $this->applyLocks([
                'product_id'   => $override->g2g_product_id,
                'product_name' => $override->g2g_product_name ?? 'Manual override',
            ], $override);
        }

        // resolveBrandAndCategory() already ran the matcher against this exact
        // candidate list while verifying the category -- reused here so a
        // category that was just confirmed confident isn't scored a second time.
        $result = $preComputedMatch ?? app(G2GProductMatcher::class)->match($product, $candidates);

        if ($result['product'] && $result['confident']) {
            Log::info("[MATCH] {$product->name}: {$result['reason']}");
            $this->clearReview($product);

            return $result['product'];
        }

        $this->queueForReview($product, $result, count($candidates));

        return null;
    }

    /**
     * Record an unmatched product so it can be reviewed and mapped by hand, rather
     * than disappearing into a failed sync log.
     */
    private function queueForReview(Product $product, array $result, int $candidateCount): void
    {
        $best = $result['product'];

        Log::warning("[MATCH REVIEW] {$product->name}: {$result['reason']}");

        MarketplaceMatchReview::updateOrCreate(
            // Keyed per marketplace: the same product can be mapped on G2G and still
            // be waiting on G2A, and one shared row would hide that.
            ['marketplace' => self::MARKETPLACE, 'product_id' => $product->id],
            [
                'product_name'        => $product->name,
                'parsed_brand'        => $result['parsed']['brand'] ?? null,
                'parsed_region'       => $result['parsed']['region'] ?? null,
                'best_score'          => $result['score'],
                'best_candidate_id'   => $best['product_id'] ?? null,
                'best_candidate_name' => $best['product_name'] ?? null,
                'runner_up_name'      => $result['runner_up']['product_name'] ?? null,
                'candidate_count'     => $candidateCount,
                'reason'              => $result['reason'],
                'status'              => MarketplaceMatchReview::STATUS_PENDING,
            ]
        );
    }

    private function clearReview(Product $product): void
    {
        MarketplaceMatchReview::forMarketplace(self::MARKETPLACE)
            ->where('product_id', $product->id)
            ->update(['status' => MarketplaceMatchReview::STATUS_RESOLVED]);
    }

    /**
     * Work out this product's G2G price.
     *
     * The calculation moved into PricingEngine so it can be tested on its own and
     * shared with G2A later. The tier model is unchanged — what the engine adds is
     * the handling this version was missing: discounts that fell between tiers,
     * products costing more than their face value, a minimum margin floor, and
     * profit measured after marketplace commission rather than before it.
     */
    private function calculatePricing(Product $product, $mapping): array
    {
        $pricing = app(PricingEngine::class)->price($product, [
            'supplier_key' => 'relograde',
            'marketplace'  => 'g2g',
        ]);

        if (! $pricing->shouldList) {
            // Priced, but not fit to publish — negative tier held for review, or the
            // sale would not clear a profit after fees. Refusing here is deliberate:
            // listing at a loss is worse than not listing.
            throw new \Exception(sprintf(
                'Pricing held "%s" back from listing: %s',
                $product->name,
                implode(' ', $pricing->notes)
            ));
        }

        return [
            'final_g2g_price'   => $pricing->listPrice,
            'original_price'    => $pricing->cost,
            'markup_percentage' => $pricing->tier ? $pricing->markupPercent : 'Custom',
            'profit_amount'     => $pricing->netProfit,
            // The currency final_g2g_price is actually expressed in -- EUR once
            // PricingEngine has converted it, or the supplier's own currency when no
            // published rate let it convert. Not the same thing as the product's own
            // face_value_currency (a PSN Canada card's face value is CAD; its price
            // is EUR), so the two must never be conflated when building the payload.
            'currency'          => $pricing->listCurrency,
        ];
    }

    private function extractDeliveryMethods($apiResponse): array
    {
        $ids = [];
        if (! empty($apiResponse['payload']['delivery_method_list'])) {
            foreach ($apiResponse['payload']['delivery_method_list'] as $delivery) {
                if (isset($delivery['delivery_method_id'])) {
                    $ids[] = (string) $delivery['delivery_method_id'];
                }
            }
        }
        return $ids;
    }

    /**
     * Record a successful push where the Offers module actually looks.
     *
     * upsertOffer() succeeding on G2G used to be the end of the story as far as our
     * own database was concerned -- nothing wrote the offer into marketplace_offers,
     * so the Offers screen stayed blank (or stock-stale) until someone ran Import
     * Offers by hand. Written against the same table, model and (marketplace,
     * offer_id) identity that ProcessG2GOffersSync already upserts against, so a
     * later import reconciles this row instead of duplicating it.
     *
     * The quantity and price stored here are the values this job itself just sent,
     * never re-read from the API response -- so an incomplete response can't zero
     * out real stock the way parsing it back would risk.
     */
    private function persistLocalOffer(
        Product $product,
        string $g2gProductId,
        string $offerId,
        float $price,
        string $currency,
        int $apiQty,
        ?string $serviceId,
        ?string $brandId,
        string $description
    ): void {
        if ($serviceId === null || $brandId === null) {
            $catalogueEntry = G2GProduct::where('product_id', $g2gProductId)->first();
            $serviceId ??= $catalogueEntry->service_id ?? null;
            $brandId   ??= $catalogueEntry->brand_id ?? null;
        }

        G2GOffer::updateOrCreate(
            ['marketplace' => self::MARKETPLACE, 'offer_id' => $offerId],
            [
                'seller_id'     => (string) config('services.g2g.user_id'),
                'offer_type'    => 'public',
                'product_id'    => $g2gProductId,
                // Neither column is nullable; ProcessG2GOffersSync falls back to the
                // same empty string when G2G's own response omits them.
                'service_id'    => $serviceId ?? '',
                'brand_id'      => $brandId ?? '',
                'offer_title'   => $product->name,
                'status'        => 'live',
                'currency'      => $currency,
                'unit_price'    => $price,
                'available_qty' => $apiQty,
                'api_qty'       => $apiQty,
                // The exact string sent to G2G in this same run -- never re-read
                // from the API response, same reasoning as price/quantity above.
                'description'   => $description,
            ]
        );
    }

    /**
     * The full description sent for a G2G offer: the product's own text, a
     * "how to redeem" block, and a closing signature.
     *
     * G2G-only and isolated here on purpose -- Product::description itself is
     * untouched, and nothing else reads this. The redeem/signature copy lives
     * in config (services.g2g.offer_redeem_instructions / offer_signature) so
     * it can be changed without a deploy.
     */
    private function buildG2GOfferDescription(Product $product): string
    {
        $sections = array_filter([
            trim((string) $product->description),
            // The config value already carries its own "How to Redeem:" header,
            // so it is used as-is rather than wrapped in another one here.
            trim((string) config('services.g2g.offer_redeem_instructions')),
            trim((string) config('services.g2g.offer_signature')),
        ], fn (string $section) => $section !== '');

        return implode("\n\n", $sections);
    }

    /**
     * How well a marketplace option fits the product.
     *
     * Two bugs lived in the old version of this, and both produced exactly the kind
     * of mismatch the client has been reporting:
     *
     *   "EUR" matched "Europe", because the currency was compared with a plain
     *   substring search. Every EUR product therefore matched the Europe option in a
     *   region group and listed against it whatever region it was really for.
     *
     *   "EUR 50" beat "EUR 25" for a 25 EUR product, because the loop kept
     *   overwriting its choice and every option matched on the currency, so the last
     *   one in the list won. The heuristic was effectively arbitrary.
     *
     * Both are fixed by matching on word boundaries and scoring rather than taking
     * the last thing that matched. The number is worth more than the currency,
     * because the currency alone cannot separate options within one group.
     */
    private function scoreAttributeName(string $attributeName, ?string $numericValue, string $currencyValue, ?string $brandSlug = null, ?string $platform = null): int
    {
        $score = 0;

        // G2G formats a four-digit-or-larger option with thousands commas --
        // "Mobile Legends 6,012 Diamonds (Global)" -- while $numericValue is a
        // bare run of digits straight from the product's own name ("6012").
        // The comma splits the option's number into "6" and "012", so a plain
        // \b6012\b never matches it at all: not a near-miss, a hard zero, for
        // every option at or above 1,000 regardless of product or currency.
        // Comparing against a comma-stripped copy is enough -- $numericValue
        // itself can never contain a comma, since it comes from \b\d+\b.
        if ($numericValue !== null
            && preg_match('/\b'.preg_quote($numericValue, '/').'\b/', str_replace(',', '', $attributeName))
        ) {
            $score += 2;
        }

        if ($currencyValue !== '' && preg_match('/\b'.preg_quote($currencyValue, '/').'\b/i', $attributeName)) {
            $score += 1;
        }

        /*
         * A modest tie-breaker, never worth more than the currency match --
         * when an attribute_list splits into differently-worded sibling
         * options that don't differ by amount at all ("Apple Gift Card" vs
         * "iTunes Gift Card", both later offering the same "EUR 5"), the
         * product's own brand_slug is the one signal that says which
         * wording it actually is. Word-boundary matched, the same guard
         * the numeric check above already uses, so a short brand can never
         * win by being a bare substring of an unrelated, longer name.
         */
        if ($brandSlug !== null && $brandSlug !== '' && preg_match('/\b'.preg_quote($brandSlug, '/').'\b/i', $attributeName)) {
            $score += 1;
        }

        /*
         * A Game Key's own platform ("Steam", "PlayStation", "Xbox") is the
         * one signal that can decide a required "...Platform..." group --
         * G2G lists console/store options there (e.g. "7 Days to Die_Platform
         * (Global)": "PC - Steam", "Playstation", "Xbox") that this method
         * otherwise has no way to tell apart: none state a number, a
         * currency, or the publisher's brand text, so every option scored
         * zero and nothing was ever selected automatically (confirmed for
         * product #3818).
         *
         * $platform is only ever non-null for a GAME_KEYS product (gated in
         * buildAndStoreOfferAttributes()), so this adds no signal, and
         * changes no score, for any other category -- including an
         * unrelated group that also happens to be named "Platform" (an
         * account/subscription "Engagement Platform" group, for instance),
         * since a non-Game-Key product simply never passes one in.
         *
         * Matched by whole token, not substring -- normalizeGameKeyPlatformKey()
         * reduces both sides to the same short keyword first, so "Steam"
         * matches "PC - Steam" without "steam" ever being tested as a bare
         * substring that could falsely hit something like "SteamVR" (a
         * different word once tokenized, not matched here).
         */
        if ($platform !== null && $platform !== '') {
            $platformKey = $this->normalizeGameKeyPlatformKey($platform);

            if ($platformKey !== '' && $this->attributeNameHasPlatformToken($attributeName, $platformKey)) {
                $score += 1;
            }
        }

        return $score;
    }

    /**
     * A Game Key's platform column reduced to one of a handful of short
     * keywords G2G's own option names actually use. Scoped entirely to this
     * one scoring rule -- deliberately not reusing G2GProductMatcher's own
     * PLATFORM_ALIASES, since that class' product/brand matching is
     * untouched by this fix and must stay that way.
     */
    private function normalizeGameKeyPlatformKey(string $platform): string
    {
        $key = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $platform) ?? '');

        return match (true) {
            $key === ''                                                      => '',
            in_array($key, ['PLAYSTATION', 'PSN', 'PS3', 'PS4', 'PS5'], true) => 'playstation',
            str_contains($key, 'XBOX')                                       => 'xbox',
            // EA rebranded its PC storefront from "Origin" to "EA App"
            // industry-wide in 2024 -- a platform/storefront rename, the
            // same class as the PLAYSTATION/PSN or SWITCH/NINTENDO
            // collapses above, not specific to any one game. G2G's own
            // catalogue may still use either term depending on when a
            // listing was created, so both map to one canonical key,
            // matched against both tokens in GAME_KEY_PLATFORM_TOKEN_ALIASES.
            in_array($key, ['ORIGIN', 'EA', 'EAAPP', 'EAPLAY'], true)        => 'ea',
            in_array($key, ['STEAM', 'PC', 'WINDOWS'], true)                 => 'steam',
            in_array($key, ['SWITCH', 'NINTENDO'], true)                     => 'nintendo',
            default                                                          => strtolower($key),
        };
    }

    /**
     * Whether $platformKey appears as a whole word in $attributeName, not
     * merely as a substring -- "steam" must match "PC - Steam" but never
     * "SteamVR" (one token, "steamvr", not equal to "steam").
     *
     * A canonical key with more than one real-world spelling
     * (GAME_KEY_PLATFORM_TOKEN_ALIASES) accepts a match on any of its
     * accepted tokens, not just the key itself -- "ea" must match both
     * "PC - EA App" and any listing still spelled "PC - Origin".
     *
     * A PC-family key (GAME_KEY_PC_FAMILY_KEYS) additionally accepts a
     * BARE "pc" token, but only when the option states no OTHER PC-family
     * launcher word at all -- confirmed live necessary for Elite
     * Dangerous's real "Elite: Dangerous_Server" group ("PC - Live
     * Server", "PC - Legacy Server"), which states no launcher at all, so
     * a Steam-platform product has no other way to match either option.
     * Never fires when a specific launcher IS stated ("PC - EA App" must
     * never match a Steam-platform product just because both say "PC" --
     * "ea" there is a real, competing signal that the direct alias check
     * above already handles correctly for its own canonical key, and this
     * fallback must not override it for a different one).
     */
    private function attributeNameHasPlatformToken(string $attributeName, string $platformKey): bool
    {
        $tokens = preg_split('/[^a-z0-9]+/i', strtolower($attributeName)) ?: [];

        $accepted = self::GAME_KEY_PLATFORM_TOKEN_ALIASES[$platformKey] ?? [$platformKey];

        foreach ($accepted as $acceptedToken) {
            if (in_array($acceptedToken, $tokens, true)) {
                return true;
            }
        }

        if (in_array($platformKey, self::GAME_KEY_PC_FAMILY_KEYS, true)
            && in_array('pc', $tokens, true)
            && empty(array_intersect(self::GAME_KEY_PC_FAMILY_LAUNCHER_TOKENS, $tokens))
        ) {
            return true;
        }

        return false;
    }

    /**
     * Put a product in the review queue because a listing attribute needs deciding.
     *
     * Recorded with no candidate and a zero score, because this is not a failure of
     * matching — the product matched fine, the marketplace simply wants an option
     * nobody can infer. The reason text is what an operator acts on, so it carries
     * the group and the choices rather than a generic message.
     */
    private function queueAttributeReview(Product $product, AttributeUnresolvedException $e): void
    {
        MarketplaceMatchReview::updateOrCreate(
            ['marketplace' => self::MARKETPLACE, 'product_id' => $product->id],
            [
                'product_name'    => $product->name,
                'parsed_brand'    => $product->brand_slug,
                'best_score'      => 0,
                'candidate_count' => count($e->available),
                'reason'          => $e->getMessage(),
                'status'          => MarketplaceMatchReview::STATUS_PENDING,
            ]
        );
    }

    /**
     * Record a product whose G2G category could not be resolved with confidence, so
     * it can be reviewed and mapped by hand rather than listed under a guess.
     */
    private function queueCategoryReview(Product $product, CategoryUnresolvedException $e): void
    {
        MarketplaceMatchReview::updateOrCreate(
            ['marketplace' => self::MARKETPLACE, 'product_id' => $product->id],
            [
                'product_name'        => $product->name,
                'parsed_brand'        => $product->brand_slug,
                'best_score'          => $e->bestScore,
                'best_candidate_name' => $e->bestCandidateName,
                'candidate_count'     => 0,
                'reason'              => $e->getMessage(),
                'status'              => MarketplaceMatchReview::STATUS_PENDING,
            ]
        );
    }

    /**
     * Whether a ranked-category candidate is even the right KIND of listing
     * for this product, before Tier 2/3 ever spends a search attempt on it.
     *
     * Deliberately not the same rule as Tier 1's historyTypeCompatible: that
     * one *requires* shared vocabulary to accept a hint, which is right for
     * a single cached guess but would be wrong here -- Tier 2/3's whole
     * broad-discovery mechanism exists precisely to reach a category that
     * shares no words at all with the product (Free Fire/Mobile Legends
     * correctly reaching "Top Up" despite "gaming gift card" and "top up"
     * having nothing in common lexically). Gating on overlap here would
     * break exactly that.
     *
     * What this catches instead is narrower and one-directional: a
     * candidate whose own name claims to be a specialised kind of listing
     * (an account/subscription service, an in-game item/skin gifting
     * service) that the product itself shows no sign of being at all --
     * "Items > Mobile Legends" for a Diamonds top-up, "Accounts > Google"
     * for a plain gift card, confirmed live as real, currently-wrong
     * matches. An ordinary category name (Top Up, Retail Gift Cards,
     * Digital Pins, Game coins, ...) makes no such claim and is never
     * touched by this check, whatever it does or doesn't share with the
     * product otherwise.
     */
    private function isCategoryTypeCompatible(Product $product, G2GCategory $category): bool
    {
        $categoryTokens = $this->tokenize($category->category_name);

        foreach ([self::ACCOUNT_CATEGORY_KEYWORDS, self::ITEM_CATEGORY_KEYWORDS] as $keywords) {
            if (array_intersect($categoryTokens, $keywords) === []) {
                continue; // this candidate doesn't claim to be this specialised kind at all
            }

            // The candidate claims to be this specialised kind -- only proceed if
            // the product's own classification shows the same signal somewhere.
            if (array_intersect($this->categorySignalTokens($product), $keywords) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Score every known G2G category against this product's own signals -- its
     * storefront classification and its raw supplier category -- instead of a single
     * blind substring lookup against one field.
     *
     * Dynamic on purpose: there is no static local-category-to-G2G-category map to
     * fall out of date as either side's taxonomy changes. A new supplier category or
     * a new G2G category is reachable the moment it shares real words with the
     * other, not after a code change teaches this method its name.
     *
     * @return array{category: ?G2GCategory, score: float, confident: bool}
     */
    private function resolveG2GCategory(Product $product): array
    {
        // baseCategorySignalTokens(), not categorySignalTokens() -- this
        // diagnostic/confidence score must not be inflated by the Game-Key
        // signal injected purely to steer rankedCategoryCandidates()'s own
        // search order (see categorySignalTokens()'s own docblock). That
        // injection is identical for every Game Key regardless of title, so
        // letting it feed this score would always report the same category
        // as the "closest guess" and could satisfy CATEGORY_CONFIDENT for
        // reasons unrelated to this specific product.
        $tokens = $this->baseCategorySignalTokens($product);

        if ($tokens === []) {
            return ['category' => null, 'score' => 0.0, 'confident' => false];
        }

        $categories = G2GCategory::all();

        $best      = null;
        $bestScore = 0.0;

        foreach ($categories as $category) {
            /*
             * A `virtual_...` id is never a real G2G category -- ProcessG2GServicesSync
             * invents one only when G2G's own /v2/services response gave a top-level
             * grouping no id of its own, because the table still needs a primary key.
             * G2G's /v2/products search rejects it outright ("invalid category id"),
             * so however well it scores it must never be the final answer -- skipping
             * it here lets the loop fall through to the next best real category, which
             * for a synthetic parent is one of its own real children.
             */
            if (str_starts_with((string) $category->category_id, 'virtual_')) {
                continue;
            }

            $score = $this->tokenOverlapScore($tokens, $this->tokenize($category->category_name));

            // On a tie prefer the more specific (child) category over its own
            // parent -- "Gift Cards > Amazon" over "Gift Cards" when both score the
            // same against a product that names its brand.
            if ($score > $bestScore || ($score > 0.0 && $score === $bestScore && $best !== null && $category->parent_id !== null && $best->parent_id === null)) {
                $bestScore = $score;
                $best      = $category;
            }
        }

        return [
            'category'  => $best,
            'score'     => $bestScore,
            'confident' => $best !== null && $bestScore >= self::CATEGORY_CONFIDENT,
        ];
    }

    /**
     * Generic, brand-agnostic words that say what *kind* of listing a product
     * is regardless of which brand it names -- "diamonds" implies a top-up
     * for any game, "wallet"/"pin" imply a gift card for any brand. Mapped to
     * the vocabulary G2G's own category names actually use ("Top Up", "Gift
     * Cards"), not to a category id or name, so this still works if a
     * category is renamed and never needs a brand added to it.
     *
     * "key"/"keys" used to be in the gift-card list too, on the reasoning
     * that a gift card is sometimes redeemed via a "wallet key". But a game
     * activation key ("Steam Key", "CD Key") says the word just as often and
     * is not a gift card at all -- "key" alone doesn't say which, so it was
     * pulling every Steam-key-style product toward "Retail Gift Cards"
     * (the #Street-Fighter-6 defect). Dropped rather than replaced with a
     * "game key" signal group of its own: the broad-discovery tier already
     * finds a real, zero-lexical-score category generically via cached
     * product history (proven for Top Up/diamonds and Digital Pins/3DMark),
     * so nothing here needs to re-guess "key" -> a specific category at all.
     */
    private const TOP_UP_SIGNAL_KEYWORDS = ['diamond', 'diamonds', 'gem', 'gems', 'coin', 'coins', 'point', 'points', 'credit', 'credits'];

    private const GIFT_CARD_SIGNAL_KEYWORDS = ['gift', 'voucher', 'vouchers', 'wallet', 'pin', 'pins'];

    /**
     * ISO codes a G2G attribute option's own name might state its amount in
     * -- read by parseAttributeDenomination() for the currency-aware
     * selection fallback. Not tied to any one brand; a code missing from
     * this list simply means that option is skipped by the fallback, the
     * same as an option CurrencyConverter has no rate for.
     */
    private const ATTRIBUTE_DENOMINATION_CURRENCIES = [
        'USD', 'EUR', 'GBP', 'CAD', 'AUD', 'CHF', 'JPY', 'INR', 'PLN', 'NOK',
        'SEK', 'DKK', 'CZK', 'RUB', 'CNY', 'ZAR', 'MXN', 'BRL', 'TRY', 'AED', 'SAR',
    ];

    /**
     * Category names that mark a candidate as a specialised kind of
     * listing -- checked by isCategoryTypeCompatible() below. Not every
     * category needs a keyword group here: an ordinary name (Top Up, Retail
     * Gift Cards, Digital Pins, Game coins, ...) is never gated by this
     * check at all, whatever it does or doesn't share with the product --
     * these two lists exist only for the narrower, specific claim "this is
     * an account/subscription service" or "this is an item/skin gifting
     * service", which most categories never make.
     */
    private const ACCOUNT_CATEGORY_KEYWORDS = ['account', 'accounts', 'subscription', 'subscriptions'];

    private const ITEM_CATEGORY_KEYWORDS = ['item', 'items', 'skin', 'skins'];

    /**
     * The words this product offers as evidence of its own category: the storefront
     * classification (store_category, already curated for exactly this gift-card
     * vs. top-up distinction — see G2GProductMatcher's use of the same column), the
     * supplier's own free-text category, and — scanned only for the generic keyword
     * classes above, never folded in wholesale — the product's own name.
     *
     * The name is scanned rather than tokenized-and-added because store_category and
     * category are short and curated, so every word in them is meaningful evidence;
     * a product name is neither -- it also carries the brand, denomination, currency
     * and region ("Free Fire 100 + 10 Diamonds - 1 USD"), and folding all of that in
     * would dilute tokenOverlapScore()'s ratio against every category, including
     * ones with nothing to do with the actual signal. Scanning it for known keyword
     * classes only adds the couple of category-vocabulary words those keywords
     * imply, with none of the noise.
     *
     * Without this, store_category/category alone are too broad to tell a diamonds
     * top-up from a retail gaming gift card ("gaming_gift_cards" covers both), so a
     * diamonds product tied at zero lexical score against every real category and
     * lost the tie to whichever one happened to sort first -- "Items" among them.
     */
    private function categorySignalTokens(Product $product): array
    {
        $tokens = $this->baseCategorySignalTokens($product);

        // A Game Key's own vocabulary ("Game Keys", "Steam Key") shares no
        // word with G2G's real taxonomy for these listings, which are
        // catalogued under Gift Cards (confirmed against cached G2GProduct
        // rows: "Gift Cards > <Title> PC - Steam > Global"). "key"/"keys" is
        // deliberately excluded from GIFT_CARD_SIGNAL_KEYWORDS (see its own
        // docblock -- a game activation key is not a gift card), so this is
        // gated on store_category directly rather than reusing that
        // name-keyword path, and applies to nothing else.
        //
        // Used only for rankedCategoryCandidates()'s own search ordering --
        // see resolveG2GCategory(), which calls baseCategorySignalTokens()
        // directly rather than this method, specifically to keep this
        // injection out of its diagnostic score. Every Game Key shares the
        // exact same store_category/category text, so this token set is
        // identical for every one of them regardless of the actual game --
        // Retail Gift Cards would otherwise always score a constant 0.33
        // there and be reported as a "closest guess" that isn't actually
        // closer for this specific product at all, and could satisfy
        // CATEGORY_CONFIDENT for some future category name without that
        // meaning anything about the title in question.
        if ($product->store_category === StoreCategory::GAME_KEYS) {
            $tokens = array_values(array_unique(array_merge($tokens, ['gift', 'cards'])));
        }

        return $tokens;
    }

    /**
     * categorySignalTokens() before any Game-Key-specific injection -- the
     * plain store_category label + category text + generic keyword
     * expansion, identical to what every non-Game-Key product already got.
     * Shared so resolveG2GCategory()'s diagnostic score and
     * rankedCategoryCandidates()'s search ranking can each decide for
     * themselves whether to add the Game Key signal on top, rather than one
     * recomputing the other's result by subtraction.
     */
    private function baseCategorySignalTokens(Product $product): array
    {
        $parts = [];

        $storeCategoryLabel = StoreCategory::all()[$product->store_category]['label'] ?? null;
        if ($storeCategoryLabel) {
            $parts[] = $storeCategoryLabel;
        }

        if ($product->category) {
            $parts[] = $product->category;
        }

        $tokens = $this->tokenize(implode(' ', $parts));

        return $this->expandGenericCategoryKeywords($tokens, $this->tokenize((string) $product->name));
    }

    /**
     * Add G2G's own category vocabulary wherever a generic keyword found in
     * $nameTokens implies it, so "diamonds" can score against "Top Up" even
     * though neither word appears in the other -- the two sides describe the
     * same kind of listing in different words, and tokenOverlapScore() only
     * ever sees literal words. Never keyed by brand, category id, or category
     * name -- only the couple of implied words are added, never $nameTokens
     * itself, so an unrelated word elsewhere in the name can't dilute the
     * score against every other category.
     */
    private function expandGenericCategoryKeywords(array $tokens, array $nameTokens): array
    {
        if (array_intersect($nameTokens, self::TOP_UP_SIGNAL_KEYWORDS) !== []) {
            $tokens = array_merge($tokens, ['top', 'up']);
        }

        if (array_intersect($nameTokens, self::GIFT_CARD_SIGNAL_KEYWORDS) !== []) {
            // "cards", not "card" -- every real gift-card category in the local
            // catalogue is plural ("Gift Cards", "Retail Gift Cards"), and a
            // singular token that never matches anything would only dilute the
            // score for a product whose name already says "gift card".
            $tokens = array_merge($tokens, ['gift', 'cards']);
        }

        return array_values(array_unique($tokens));
    }

    /** Lowercase, punctuation-stripped words, ready to compare across catalogs. */
    private function tokenize(?string $value): array
    {
        $value = strtolower((string) $value);
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';

        return array_values(array_unique(array_filter(preg_split('/\s+/', trim($value)) ?: [])));
    }

    /**
     * Jaccard overlap between two token sets, scaled to [0, 1] the same way
     * G2GProductMatcher scores a brand -- what share of the combined vocabulary the
     * two sides actually agree on, so "Gaming Gift Cards" scores high against "Gift
     * Cards" and scores nothing at all against "Game Top-Up", which shares no word
     * with it.
     */
    private function tokenOverlapScore(array $a, array $b): float
    {
        if (empty($a) || empty($b)) {
            return 0.0;
        }

        $shared = array_intersect($a, $b);

        if (empty($shared)) {
            return 0.0;
        }

        return count($shared) / count(array_unique(array_merge($a, $b)));
    }

    /**
     * Find the attribute an operator pinned for this group, if they pinned one.
     *
     * Groups are named freely by the marketplace, so they are matched loosely: a
     * group called "Denomination" or "Face Value" both answer to the locked value,
     * and "Region" and "Server Region" both answer to the locked region.
     *
     * Throws when a lock is set and the marketplace offers nothing matching it.
     * Falling back would publish against something the operator explicitly rejected,
     * and they would have no way of knowing.
     *
     * $attributeList is searched rather than always $group['attribute_list'] so a
     * lock can also resolve a choice among a parent attribute's own
     * sub_attribute_list children -- $group still identifies which group this is
     * (its name is what decides whether a lock applies at all), it just isn't
     * necessarily the list being picked from.
     */
    private function lockedAttributeFor(array $group, ?MarketplaceProductOverride $override, array $attributeList, ?string $parentAttributeId = null): ?array
    {
        if (! $override || ! $override->hasLockedAttributes()) {
            return null;
        }

        $groupName = strtolower($group['attribute_group_name'] ?? '');
        $locks     = $override->lockedAttributes();

        // A locked platform answers "which platform", a question only a real,
        // top-level platform group asks. A dependent group reached through
        // another attribute's sub_attribute_group_list is a different question
        // entirely (here, "which denomination") -- it just happens to inherit
        // "Platform" in its own name from the parent it hangs off of (G2G's
        // own "3DMark_Platform_Deno"), which used to be read as still being a
        // platform group purely from that substring, so the platform lock won
        // there too and silently answered the wrong question. $parentAttributeId
        // is null only for a group straight out of the top-level
        // attribute_group_list, never for one reached via recursion, so it's
        // what distinguishes the two without depending on either group's name.
        $isDependentGroup = $parentAttributeId !== null;

        $wanted = match (true) {
            str_contains($groupName, 'region')                                     => $locks['region'] ?? null,
            ! $isDependentGroup && str_contains($groupName, 'platform')             => $locks['platform'] ?? null,
            str_contains($groupName, 'categor')                                    => $locks['category'] ?? null,
            str_contains($groupName, 'denomination'),
            str_contains($groupName, 'value'),
            str_contains($groupName, 'amount')                                     => $locks['value'] ?? null,

            // Some marketplaces name the group after the brand itself rather than
            // after what it selects -- G2G's "1-800-FLOWERS (US)" group is really a
            // denomination picker, it just isn't spelled that way. If the group name
            // is the locked platform, the locked value is what it's there to answer.
            // Same reasoning as above: only a top-level group can be this kind of
            // brand-named platform picker.
            ! $isDependentGroup && isset($locks['platform']) && $locks['platform'] !== ''
                && str_contains($groupName, strtolower((string) $locks['platform']))  => $locks['value'] ?? null,

            default                                                                => null,
        };

        if ($wanted === null || $wanted === '') {
            return null;
        }

        $wantedText = strtolower(trim((string) $wanted));

        // Same reasoning as scoreAttributeName()'s own numeric match: a plain
        // substring check lets "5" match inside "50" ("Steam Wallet Code USD 50"
        // winning a lock of exactly 5, because "5" is textually inside "50") --
        // the number has to stand as its own token, not merely appear somewhere
        // in a longer one.
        $numericToken = is_numeric($wanted)
            ? rtrim(rtrim(number_format((float) $wanted, 2, '.', ''), '0'), '.')
            : null;

        foreach ($attributeList as $attr) {
            if (! is_array($attr) || ! isset($attr['attribute_id'])) {
                continue;
            }

            $name = strtolower((string) ($attr['attribute_name'] ?? ''));

            // Same comma-formatting mismatch scoreAttributeName() has: G2G
            // writes "6,012" for a locked value of 6012, and a plain \b6012\b
            // never matches a number split by a thousands comma.
            $numericMatch = $numericToken !== null
                && $numericToken !== ''
                && preg_match('/\b'.preg_quote($numericToken, '/').'\b/', str_replace(',', '', $name)) === 1;

            // A locked region of "EU" must still match "Europe (EU)" -- so this
            // stays a substring-style comparison, not exact equality -- but it
            // has to stand as its own token the way the numeric match above
            // already does. A plain str_contains() let a locked platform of
            // "pc" win "3DMark + PCMark 10 + VRMark - Key" purely because "pc"
            // is textually inside "PCMark", the same defect class the numeric
            // match was already guarded against.
            $wordMatch = preg_match('/\b'.preg_quote($wantedText, '/').'\b/', $name) === 1;

            if ($name === $wantedText || $wordMatch || $numericMatch) {
                return $attr;
            }
        }

        throw new AttributeUnresolvedException(
            $group['attribute_group_name'] ?? 'attribute',
            (string) $wanted,
            array_values(array_filter(array_map(
                fn ($a) => is_array($a) ? ($a['attribute_name'] ?? null) : null,
                $attributeList
            )))
        );
    }

    private function buildAndStoreOfferAttributes(
        $apiResponse,
        string $g2gProductId,
        Product $product,
        ?MarketplaceProductOverride $override = null,
        bool $updateMapping = true
    ): array {
        $offerAttributes = [];

        /*
         * A Game Key has no denomination, so $currencyValue is always
         * empty here -- but $numericValue is NOT blanket-suppressed
         * anymore. It used to be, to stop "7 Days to Die Steam Key
         * GLOBAL" producing numericValue "7", which matched as a whole
         * word inside BOTH "7 Days to Die - Key" and "7 Days to Die
         * 2-Pack - Key" (both restate the title verbatim) -- but that
         * exact 3-option case was already correctly caught by
         * selectAttribute()'s own tie-detector regardless (both score the
         * same, tie, refuse), and blanket suppression had a real,
         * separate cost: it also disabled the one case where a Game
         * Key's own number IS the correct, necessary signal -- a franchise
         * brand's "_Series" attribute group listing every entry
         * ("Yakuza_Platform_Series": Yakuza 0, Yakuza Kiwami, Kiwami 2, ...),
         * distinguishable only by the number each product's own title
         * states. Confirmed live: "Yakuza 0" is the only one of ten
         * sibling options containing "0" -- a clean, correct, unique
         * score with nothing to tie against, exactly as safe as any other
         * unique numeric match already trusted for non-Game-Key products.
         *
         * The actual, narrower risk blanket suppression was guarding
         * against is a number that is simply restating the MATCHED G2G
         * BRAND's own title ("7" is literally part of "7 Days to Die",
         * the brand this product already confidently resolved to) --
         * every sibling option under that brand restates the same title,
         * so that number carries zero discriminating information between
         * them, tie-detector or not, and must not be trusted. "0" is not
         * part of "Yakuza" (the matched brand), so it genuinely does
         * discriminate. This is read off G2GProduct's own already-cached
         * product_name for $g2gProductId (written by lookupG2GProductId()
         * earlier in this same run, no extra live call needed) -- never a
         * brand name list, so it generalises to any franchise, not just
         * the ones seen so far.
         */
        $titleLeftoverTokens = null;

        if ($product->store_category === StoreCategory::GAME_KEYS) {
            preg_match_all('/\b\d+\b/', $product->name, $allMatches);
            $numericValue = $allMatches[0] ? end($allMatches[0]) : null;

            $matchedBrandText = (string) G2GProduct::where('product_id', $g2gProductId)->value('product_name');

            if ($numericValue !== null
                && $matchedBrandText !== ''
                && preg_match('/\b'.preg_quote($numericValue, '/').'\b/', $matchedBrandText)
            ) {
                $numericValue = null;
            }

            /*
             * What the local title states beyond the brand it already,
             * confidently matched -- "scandinavia" for "Euro Truck
             * Simulator 2 - Scandinavia", nothing at all for a plain
             * "Euro Truck Simulator 2" key. Read off the SAME cached
             * G2GProduct row the numeric suppression above already reads
             * (service > brand > region), so no extra lookup is needed.
             * Used only by selectGameKeyBaseGameOrDlcVariant() below --
             * never to pick a brand or category, only to decide, as a
             * last resort, between a literal "Base Game" option and one
             * G2G itself labels as a DLC/expansion variant.
             */
            if ($matchedBrandText !== '') {
                $leftoverMatcher    = new G2GProductMatcher();
                $localTitleTokens   = $this->meaningfulBrandTokens($leftoverMatcher, Product::normaliseTitle(
                    $product->name, $product->platform, $product->region_code
                ));
                $matchedBrandTokens = $this->meaningfulBrandTokens(
                    $leftoverMatcher,
                    $this->matchedBrandNameSegment($matchedBrandText)
                );

                $titleLeftoverTokens = array_values(array_diff($localTitleTokens, $matchedBrandTokens));
            }

            $currencyValue = '';
        } else {
            // The last number, not the first. A brand name that is itself a number
            // sequence -- "1-800-Flowers" -- puts a "1" before the real denomination,
            // and \b\d+\b matched that first: "1-800-Flowers 75 USD" resolved against
            // the "1" every attribute in the group shares, not the 75 that actually
            // distinguishes them. Denominations are conventionally stated after the
            // brand, so the last number is the safer read.
            preg_match_all('/\b\d+\b/', $product->name, $allMatches);
            $numericValue = $allMatches[0] ? end($allMatches[0]) : null;

            preg_match('/\b(USD|EUR|GBP|SEK|AED|MXN|JPY|TRY|AUD|CAD|CHF|PLN|BRL|RUB|INR|SAR)\b/i', $product->name, $currMatch);
            $currencyValue = strtoupper($currMatch[0] ?? '');

            /*
             * A bare-titled product -- "App Store & iTunes France", nothing
             * else -- states its denomination nowhere in its own name, even
             * though the database already has it in face_value_amount /
             * face_value_currency (Product::withDenomination() already reads
             * these as a fallback for the storefront's own display name, for
             * exactly this reason). Read only when the name itself said
             * nothing, so a name that does state one is never overridden.
             */
            if ($numericValue === null && $product->face_value_amount !== null) {
                $numericValue = rtrim(rtrim(number_format((float) $product->face_value_amount, 2, '.', ''), '0'), '.');
            }

            if ($currencyValue === '' && $product->face_value_currency) {
                $currencyValue = strtoupper($product->face_value_currency);
            }
        }

        // A Game Key's own platform column ("Steam", "PlayStation", "Xbox")
        // is the one signal that can decide a required "...Platform..."
        // group G2G offers no other way to resolve automatically -- see
        // scoreAttributeName()'s own docblock. Null for every other
        // category, so nothing else here ever receives a platform value to
        // score against at all.
        $platform = $product->store_category === StoreCategory::GAME_KEYS
            ? $product->platform
            : null;

        if (! empty($apiResponse['payload']['attribute_group_list'])) {
            foreach ($apiResponse['payload']['attribute_group_list'] as $group) {
                $offerAttributes = array_merge($offerAttributes, $this->resolveAttributeGroup(
                    $group,
                    $g2gProductId,
                    $override,
                    $numericValue,
                    $currencyValue,
                    null,
                    $product->brand_slug,
                    $platform,
                    $titleLeftoverTokens
                ));
            }
        }

        if (! empty($offerAttributes) && $updateMapping) {
            $firstAttr = $offerAttributes[0];
            G2GProductMapping::where('product_id', $product->id)->update([
                'attribute_group_id' => $firstAttr['attribute_group_id'],
                'attribute_id'       => $firstAttr['attribute_id'],
            ]);
        }

        return $offerAttributes;
    }

    /**
     * Resolve offer attributes for a manual fetch (no mapping update).
     *
     * Thin wrapper around buildAndStoreOfferAttributes() with updateMapping = false.
     * Used by G2GOfferController@fetchAttributes to avoid mutating G2GProductMapping.
     */
    public function resolveAttributesForFetch(
        $apiResponse,
        string $g2gProductId,
        Product $product,
        ?MarketplaceProductOverride $override = null
    ): array {
        return $this->buildAndStoreOfferAttributes(
            $apiResponse,
            $g2gProductId,
            $product,
            $override,
            false // do not write to G2GProductMapping
        );
    }

    /**
     * Pick one attribute out of a list -- the heuristic first, then a locked
     * override if one applies, exactly as resolveAttributeGroup() always did
     * for a group's own top-level attribute_list. Factored out so the same
     * rules apply identically one level down, when $attributeList is a
     * parent attribute's own sub_attribute_list instead: neither the scoring
     * nor the lock-matching needs to know which case it's in.
     *
     * Every candidate seen is still cached into G2GProductAttribute /
     * G2GProductAttributeRelation here, parent or child, the same as before --
     * this only changes which one of them is allowed to end up in
     * offer_attributes, not what gets recorded locally.
     */
    private function selectAttribute(
        array $attributeList,
        string $groupId,
        string $g2gProductId,
        ?MarketplaceProductOverride $override,
        ?string $numericValue,
        ?string $currencyValue,
        ?string $parentAttributeId,
        array $group,
        ?string $brandSlug = null,
        ?string $platform = null,
        ?array $titleLeftoverTokens = null
    ): ?array {
        $selectedAttr = null;
        $bestScore    = 0;
        $tied         = false;

        foreach ($attributeList as $attr) {
            if (! is_array($attr) || ! isset($attr['attribute_id'])) continue;

            G2GProductAttribute::updateOrCreate(
                ['attribute_id' => $attr['attribute_id']],
                ['attribute_name' => $attr['attribute_name'] ?? 'Unknown Attribute']
            );

            G2GProductAttributeRelation::updateOrCreate(
                [
                    'product_id'         => $g2gProductId,
                    'attribute_group_id' => $groupId,
                    'attribute_id'       => $attr['attribute_id'],
                ],
                [
                    'parent_attribute_id' => $attr['parent_attribute_id'] ?? $parentAttributeId,
                ]
            );

            $attrName = $attr['attribute_name'] ?? '';
            $score    = $this->scoreAttributeName($attrName, $numericValue, $currencyValue, $brandSlug, $platform);

            if ($score > $bestScore) {
                $bestScore    = $score;
                $selectedAttr = $attr;
                $tied         = false;
            } elseif ($score === $bestScore && $score > 0) {
                // Two options fit equally well, so neither is the answer.
                $tied = true;
            }
        }

        // A tie is not a decision. Publishing either would be a coin toss
        // dressed up as a match.
        if ($tied) {
            $selectedAttr = null;
        }

        /*
         * A locked attribute beats the guess above.
         *
         * Someone pinned it precisely because the automatic answer was
         * wrong, so anything resolved here has to give way — otherwise
         * their decision is silently undone on the next sync and the
         * listing goes back to being wrong with no indication why.
         */
        $locked = $this->lockedAttributeFor($group, $override, $attributeList, $parentAttributeId);

        if ($locked !== null) {
            $selectedAttr = $locked;
        }

        /*
         * Exactly one real option is not a guess -- there is nothing to
         * choose between. A required dependent group with a single child
         * (G2G's own shape: a platform's "_Deno" group offering only "Base
         * Game" because that title has no edition/DLC variants) used to be
         * refused here just because that one option's name states no
         * number, currency, brand, or platform word for scoreAttributeName()
         * to match -- even though selecting it carries none of the
         * ambiguity risk a multi-option tie or a zero-score field of several
         * candidates does. Checked generically on $attributeList itself, not
         * on any option's name or id, so this applies to any group (Game Key
         * or otherwise) that happens to have exactly one real entry.
         *
         * Gated on the one option itself stating no parseable denomination
         * (parseAttributeDenomination() -- the same reader
         * selectByCurrencyConvertedFaceValue() below uses). A "Base Game"
         * or "Standard Edition" option states none, so there is genuinely
         * nothing further to verify. An option that DOES state an amount
         * ("TestVoucher USD 10") is a different situation entirely: the
         * product may still state its own face value in a different
         * currency with no known FX rate to compare them, which is a real,
         * confirmed mismatch, not an absence of information -- count alone
         * must never short-circuit that still-pending verification (see
         * test_a_missing_fx_rate_stays_unresolved, a single option that
         * must stay unresolved, not be waved through for being the only
         * one present).
         */
        if ($selectedAttr === null) {
            $validOptions = array_values(array_filter(
                $attributeList,
                fn ($attr) => is_array($attr) && isset($attr['attribute_id'])
            ));

            if (count($validOptions) === 1) {
                $onlyOption = $validOptions[0];
                $parsedDenomination = $this->parseAttributeDenomination((string) ($onlyOption['attribute_name'] ?? ''));

                if ($parsedDenomination['amount'] === null) {
                    $selectedAttr = $onlyOption;
                }
            }
        }

        /*
         * Base Game vs. a DLC/expansion sibling, Game-Key scoped, generic
         * G2G vocabulary only -- see selectGameKeyBaseGameOrDlcVariant()'s
         * own docblock for the full reasoning and why it is deliberately
         * narrower than it might first appear (confirmed necessary against
         * an existing, already-approved 7 Days to Die refusal test).
         */
        if ($selectedAttr === null && $titleLeftoverTokens !== null) {
            $selectedAttr = $this->selectGameKeyBaseGameOrDlcVariant($attributeList, $titleLeftoverTokens);
        }

        /*
         * A currency-aware fallback, tried only once literal matching and a
         * lock have both had their chance and found nothing -- never in
         * place of them. Some suppliers (Mifinity is the case this was
         * found against) price the same real-world voucher in the buyer's
         * local currency, while G2G only lists it in a handful of fixed
         * amounts in one currency; no literal text match can ever bridge
         * that, only a real conversion can.
         */
        if ($selectedAttr === null) {
            $selectedAttr = $this->selectByCurrencyConvertedFaceValue($attributeList, $numericValue, $currencyValue);
        }

        return $selectedAttr;
    }

    /**
     * The narrow, generic Base-Game-vs-DLC rule: engages only when the
     * group offers EXACTLY two real options, one of which is literally
     * "Base Game" (G2G's own fixed convention word -- confirmed verbatim
     * across multiple, unrelated franchises, never a game or publisher
     * name) and the OTHER is one G2G itself labels as a variant using its
     * own closed vocabulary (GAME_KEY_DLC_VARIANT_TERMS: "dlc",
     * "downloadable content", "expansion", ...). Confirmed live necessary
     * for Euro Truck Simulator 2's real "..._Platform_Deno" shape
     * (["Base Game", "Downloadable Content"]), where neither option
     * states a number, currency, brand, or platform token for
     * scoreAttributeName() to use at all.
     *
     * $titleLeftoverTokens is whatever the local title states beyond the
     * brand it already matched (see buildAndStoreOfferAttributes()) --
     * empty for a plain "Euro Truck Simulator 2" key (nothing left over,
     * so "Base Game" is correct), non-empty for "Euro Truck Simulator 2 -
     * Scandinavia" ("scandinavia" left over, so the DLC-vocabulary sibling
     * is correct).
     *
     * Deliberately does NOT fire just because the sibling is "something
     * other than Base Game" -- confirmed live unsafe: "7 Days to Die -
     * Key" is the exact same two-option shape, but merely restates the
     * title with no edition/DLC meaning at all, and an already-approved
     * test requires that case to keep refusing. Requiring the sibling to
     * match G2G's own DLC vocabulary is what tells the two apart without
     * naming either game.
     *
     * Deliberately scoped to exactly two options -- three or more
     * differently-named variants (e.g. several distinct map DLCs) would
     * need to match the leftover text against a SPECIFIC name, a
     * different and stronger claim this rule does not make; it stays
     * silent (returns null) rather than guess among them.
     */
    private function selectGameKeyBaseGameOrDlcVariant(array $attributeList, array $titleLeftoverTokens): ?array
    {
        $validOptions = array_values(array_filter(
            $attributeList,
            fn ($attr) => is_array($attr) && isset($attr['attribute_id'], $attr['attribute_name'])
        ));

        if (count($validOptions) !== 2) {
            return null;
        }

        $baseGameIndex = null;
        $siblingIndex  = null;

        foreach ($validOptions as $index => $attr) {
            if (strcasecmp(trim((string) $attr['attribute_name']), 'Base Game') === 0) {
                $baseGameIndex = $index;
            } else {
                $siblingIndex = $index;
            }
        }

        if ($baseGameIndex === null || $siblingIndex === null) {
            return null;
        }

        $siblingName = strtolower((string) $validOptions[$siblingIndex]['attribute_name']);

        $siblingIsDlcVariant = false;

        foreach (self::GAME_KEY_DLC_VARIANT_TERMS as $term) {
            if (str_contains($siblingName, $term)) {
                $siblingIsDlcVariant = true;

                break;
            }
        }

        if (! $siblingIsDlcVariant) {
            return null;
        }

        return empty($titleLeftoverTokens) ? $validOptions[$baseGameIndex] : $validOptions[$siblingIndex];
    }

    /**
     * Select a candidate by converting its own stated denomination into the
     * product's currency and comparing it to the product's own face value --
     * strictly. Only ever engaged as a fallback (see selectAttribute()), and
     * only ever selects when it can prove a single, unambiguous match:
     *
     *   - A candidate whose currency the rate provider does not know, or
     *     whose name states no clear amount+currency at all, is skipped --
     *     never guessed at.
     *   - "Closest" is never good enough on its own: a candidate only
     *     counts when it lands within config('services.currency.fx_face_value_tolerance_percent')
     *     of the product's face value, however far every other candidate is.
     *   - Zero candidates within tolerance, or more than one, both leave the
     *     product unresolved -- the exact same "no arbitrary fallback" rule
     *     the literal heuristic above already follows for a plain numeric
     *     tie. Two candidates both landing inside tolerance is not evidence
     *     of which one is right, only that tolerance alone cannot decide.
     *
     * Candidates already sharing the product's own currency are skipped
     * here -- literal matching just had its full, unmodified chance at
     * those, and this fallback adds nothing for them.
     */
    private function selectByCurrencyConvertedFaceValue(array $attributeList, ?string $numericValue, string $currencyValue): ?array
    {
        if ($numericValue === null || $currencyValue === '') {
            return null;
        }

        $faceValue = (float) $numericValue;

        if ($faceValue <= 0) {
            return null;
        }

        $fx = app(CurrencyConverter::class);

        $faceValueUsd = $fx->toUsd($faceValue, $currencyValue);

        // The product's own currency has no known rate -- nothing here can
        // be compared to anything, for any candidate.
        if ($faceValueUsd === null) {
            return null;
        }

        $tolerancePercent = (float) config('services.currency.fx_face_value_tolerance_percent', 5);
        $matches          = [];

        foreach ($attributeList as $attr) {
            if (! is_array($attr) || ! isset($attr['attribute_id'], $attr['attribute_name'])) continue;

            $parsed = $this->parseAttributeDenomination((string) $attr['attribute_name']);

            if ($parsed['amount'] === null || $parsed['currency'] === null) continue;

            if (strtoupper($parsed['currency']) === strtoupper($currencyValue)) continue;

            $candidateUsd = $fx->toUsd($parsed['amount'], $parsed['currency']);

            if ($candidateUsd === null || $candidateUsd <= 0) continue;

            $percentOff = abs($candidateUsd - $faceValueUsd) / $faceValueUsd * 100;

            if ($percentOff <= $tolerancePercent) {
                $matches[] = $attr;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * A G2G attribute option's own stated currency + amount, read off its
     * name -- "Mifinity eVoucher USD 25 (Global)", "...RUB 15,000 (RU)".
     * Comma-grouped thousands are handled, since several real G2G
     * denominations are written that way. No match -> null/null, never
     * guessed -- selectByCurrencyConvertedFaceValue() already treats that
     * the same as any other candidate it can't compare.
     *
     * @return array{amount: ?float, currency: ?string}
     */
    private function parseAttributeDenomination(string $attributeName): array
    {
        $codes         = implode('|', self::ATTRIBUTE_DENOMINATION_CURRENCIES);
        $amountPattern = '(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,2})?';

        if (preg_match('/\b('.$codes.')\s*('.$amountPattern.')\b/i', $attributeName, $m)) {
            return ['amount' => (float) str_replace(',', '', $m[2]), 'currency' => strtoupper($m[1])];
        }

        if (preg_match('/\b('.$amountPattern.')\s*('.$codes.')\b/i', $attributeName, $m)) {
            return ['amount' => (float) str_replace(',', '', $m[1]), 'currency' => strtoupper($m[2])];
        }

        return ['amount' => null, 'currency' => null];
    }

    /**
     * The bare brand segment of a cached G2GProduct row's own product_name
     * ("Gift Cards > 7 Days to Die > Global" -> "7 Days to Die") -- used
     * only to compute the Game-Key title-leftover signal
     * buildAndStoreOfferAttributes() feeds to selectGameKeyBaseGameOrDlcVariant().
     * Falls back to the whole string when it isn't the expected three-part
     * shape, which only ever makes the leftover set smaller (never
     * fabricates a false leftover), so it costs nothing to be permissive
     * here.
     */
    private function matchedBrandNameSegment(string $cachedProductName): string
    {
        $parts = explode(' > ', $cachedProductName);

        return count($parts) === 3 ? trim($parts[1]) : $cachedProductName;
    }

    /**
     * Resolve one attribute group (top-level or nested) and, if it turns out
     * to depend on a further group, resolve that too.
     *
     * G2G's schema is not flat: picking one attribute can reveal an entirely
     * new required group nested under it (attribute_list[n].sub_attribute_group_list)
     * that has no other way of being discovered -- it is absent from the
     * top-level attribute_group_list entirely, and upsertOffer() rejects the
     * offer if it's owed but missing ("missing dependent attribute_group_id").
     * $parentAttributeId is only ever the id of the attribute whose branch is
     * being descended -- a sibling attribute's own sub-groups are never
     * touched, so nothing here is scoped by product, category, or brand name.
     *
     * @return array<int, array{attribute_group_id: string, attribute_id: string}>
     */
    private function resolveAttributeGroup(
        array $group,
        string $g2gProductId,
        ?MarketplaceProductOverride $override,
        ?string $numericValue,
        ?string $currencyValue,
        ?string $parentAttributeId,
        ?string $brandSlug = null,
        ?string $platform = null,
        ?array $titleLeftoverTokens = null
    ): array {
        if (empty($group['attribute_group_id'])) {
            return [];
        }

        $groupId = (string) $group['attribute_group_id'];

        G2GProductAttributeGroup::updateOrCreate(
            [
                'attribute_group_id' => $groupId,
                'product_id'         => $g2gProductId,
            ],
            [
                'attribute_group_name' => $group['attribute_group_name'] ?? 'Unknown Group',
                'input_field'          => $group['input_field'] ?? 'select',
                'is_required'          => isset($group['is_required']) ? (int) $group['is_required'] : 1,
            ]
        );

        if (empty($group['attribute_list'])) {
            return [];
        }

        $selectedAttr = $this->selectAttribute(
            $group['attribute_list'],
            $groupId,
            $g2gProductId,
            $override,
            $numericValue,
            $currencyValue,
            $parentAttributeId,
            $group,
            $brandSlug,
            $platform,
            $titleLeftoverTokens
        );

        /*
         * G2G's attribute_list is not always flat: a "parent" entry can carry
         * its own sub_attribute_list of real, submittable children instead of
         * being one itself ("Apple Music Plays" grouping "50,000 Music Plays",
         * "25,000 Music Plays", ... -- upsertOffer() rejects a parent's own id
         * outright, "cannot use parent_id 'X' as attribute_id"). Descended the
         * exact same way a top-level pick is made -- same scoring, same lock
         * check, just against the child list instead -- for as many levels as
         * the data actually has; nothing here assumes exactly one. A flat
         * group (every case that already worked) never enters this loop at
         * all, since sub_attribute_list is empty/absent for a real leaf.
         */
        while ($selectedAttr !== null && ! empty($selectedAttr['sub_attribute_list'])) {
            $selectedAttr = $this->selectAttribute(
                $selectedAttr['sub_attribute_list'],
                $groupId,
                $g2gProductId,
                $override,
                $numericValue,
                $currencyValue,
                (string) $selectedAttr['attribute_id'],
                $group,
                $brandSlug,
                $platform,
                $titleLeftoverTokens
            );
        }

        /*
         * No arbitrary fallback.
         *
         * This used to settle for $group['attribute_list'][0] — whichever
         * option happened to come first — so a product could publish
         * against the wrong denomination or region and look perfectly
         * healthy. A required attribute nobody can decide goes to the
         * review queue instead; an optional one is simply left out. A
         * parent whose children couldn't be confidently narrowed down ends
         * up here too -- its own id is never a fallback, exactly like any
         * other undecidable case.
         */
        if (! $selectedAttr) {
            $isRequired = ! isset($group['is_required']) || (bool) $group['is_required'];

            if ($isRequired) {
                throw new AttributeUnresolvedException(
                    $group['attribute_group_name'] ?? 'attribute',
                    null,
                    array_values(array_filter(array_map(
                        fn ($a) => is_array($a) ? ($a['attribute_name'] ?? null) : null,
                        $group['attribute_list']
                    )))
                );
            }

            return [];
        }

        $offerAttributes = [[
            'attribute_group_id' => $groupId,
            'attribute_id'       => (string) $selectedAttr['attribute_id'],
        ]];

        // Only the branch actually chosen can owe G2G a dependent group -- an
        // attribute that wasn't selected never had its own sub-groups touched.
        foreach ($selectedAttr['sub_attribute_group_list'] ?? [] as $subGroup) {
            if (! is_array($subGroup)) continue;

            $offerAttributes = array_merge($offerAttributes, $this->resolveAttributeGroup(
                $subGroup,
                $g2gProductId,
                $override,
                $numericValue,
                $currencyValue,
                (string) $selectedAttr['attribute_id'],
                $brandSlug,
                $platform,
                $titleLeftoverTokens
            ));
        }

        return $offerAttributes;
    }
}