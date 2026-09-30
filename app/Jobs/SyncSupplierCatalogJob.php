<?php

namespace App\Jobs;

use App\Models\SupplierProductOffer;
use App\Models\SyncLog;
use App\Models\Product;
use App\Services\Catalog\ImageOrientation;
use App\Services\Catalog\StoreCategory;
use App\Services\AdminAlertService;
use App\Services\CurrencyConverter;
use App\Services\Suppliers\Data\SupplierProductData;
use App\Services\Suppliers\Exceptions\SupplierRateLimitException;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pulls one supplier's catalog into the unified tables — plan Phase 2a Step 6.
 *
 * The plan's rule that shapes this job: "Never modify existing product data on a
 * failed sync — only update on successful response."
 *
 * That rules out the usual mark-all-stale-then-refresh approach. If a sync dies
 * halfway through, that pattern leaves every product the run had not yet reached
 * flagged unavailable, and the storefront empties itself over an API blip. Here
 * each product is written as it arrives, and offers are only retired once a run has
 * completed in full.
 */
class SyncSupplierCatalogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The connector already throttles itself, so retries here are about surviving
     * transient network faults, not about pushing harder.
     */
    public int $tries = 3;

    public int $backoff = 60;

    /**
     * A rate-limit pause releases the job, and a release burns an attempt.
     *
     * Three attempts is right for surviving a flaky API but far too few for a
     * catalogue that needs dozens of pauses to get through: Keybin alone is over
     * fifty thousand products at twenty requests a minute. A deadline lets it pause
     * as often as it needs while still refusing to grind on something broken.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(6);
    }

    /**
     * How long one slice of a walk may run before it hands over to the next.
     *
     * The worker kills a job at its timeout with a signal, which cannot be caught,
     * so a catalogue too large to finish inside that window does not pause — it
     * dies, and everything it had not yet reached is simply never imported. That is
     * what was happening to Keybin: seven timed-out jobs, and all 7,424 game keys
     * left with no artwork or description while the sync log said nothing was wrong.
     *
     * Stopping short of the worker's own limit turns that into the same clean
     * hand-off a rate-limit pause already does.
     */
    private const SLICE_SECONDS = 240;

    private function sliceSeconds(): float
    {
        return (float) config('services.sync.slice_seconds', self::SLICE_SECONDS);
    }

    public function __construct(
        public readonly string $supplierKey,
        public readonly array $filters = [],
    ) {
    }

    /** Comfortably above the slice deadline, so the deadline is what stops a walk. */
    public int $timeout = 600;

    public function handle(
        SupplierRegistry $registry,
        CurrencyConverter $fx,
        AdminAlertService $alerts
    ): void {
        if (! $registry->has($this->supplierKey)) {
            Log::warning("[SYNC] No connector registered for {$this->supplierKey}.");

            return;
        }

        $connector = $registry->get($this->supplierKey);

        if (! $connector->isConfigured()) {
            Log::info("[SYNC] Skipping {$this->supplierKey}: no credentials configured.");

            return;
        }

        /*
         * One walk per supplier at a time.
         *
         * Every pause dispatches a continuation, so a second walk started while one
         * is in flight does not queue behind it — it forks. Four Zendit chains ended
         * up interleaving, each resuming from its own page and all competing for the
         * same rate limit, so most slices imported nothing and the catalogue never
         * advanced. The lock is held by the walk, not the job, and is passed down the
         * chain in the filters.
         */
        $marker = 'sync:walk:'.$this->supplierKey;
        $mine   = (bool) ($this->filters['holds_lock'] ?? false);

        if (! $mine && ! Cache::add($marker, true, now()->addMinutes(20))) {
            Log::info("[SYNC] {$this->supplierKey} already has a walk in progress; not starting a second.");

            return;
        }

        /*
         * And only one supplier at a time across the whole system.
         *
         * Four connectors walking at once is four sets of rate limits being pushed
         * simultaneously, and it is what made the logs read as a wall of pauses. A
         * supplier that arrives while another is walking is put in a queue and
         * started by whichever walk finishes, so the work still happens, just in
         * turn rather than all at once.
         */
        if (! $mine && ! Cache::add('sync:walking', $this->supplierKey, now()->addMinutes(20))) {
            $holder = Cache::get('sync:walking');

            if ($holder !== $this->supplierKey) {
                // Only this supplier's own marker. Deferring is not finishing, so the
                // waiting queue must not be popped here.
                Cache::forget($marker);
                self::queueBehind($this->supplierKey);

                Log::info("[SYNC] {$this->supplierKey} deferred; {$holder} is walking. Queued to run next.");

                return;
            }
        }

        /*
         * Refreshed by each slice rather than held for the whole walk. A chain that
         * dies mid-way stops refreshing, the marker lapses, and the next scheduled
         * run is free to start — no stuck supplier needing a human to clear a lock.
         */
        Cache::put($marker, true, now()->addMinutes(20));
        Cache::put('sync:walking', $this->supplierKey, now()->addMinutes(20));

        $syncLog = SyncLog::create([
            'provider'   => $this->supplierKey,
            'type'       => 'catalog_sync',
            'entity'     => 'SupplierCatalog',
            'status'     => 'running',
            'started_at' => now(),
            'payload'    => ['filters' => $this->filters],
        ]);

        /*
         * One id for the whole walk, however many slices it takes.
         *
         * Every offer this walk sees is stamped with it, and retirement is then just
         * "which offers of this supplier's does this walk not carry" — exact, and
         * holding nothing in memory.
         */
        $runId = (string) ($this->filters['run_id'] ?? \Illuminate\Support\Str::uuid());

        /*
         * Whether the walk began at the first page, carried forward through the
         * slices. A walk started partway through has no way of knowing what is on the
         * pages before it, so it is never allowed to retire anything.
         */
        $walkedFromStart = (bool) ($this->filters['walked_from_start']
            ?? ((int) ($this->filters['start_page'] ?? 1) <= 1));

        $stats = ['total' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];

        $carried = Cache::get('sync:progress:'.$this->supplierKey, []);
        $importedBefore = ($carried['run_id'] ?? null) === $runId ? (int) ($carried['imported'] ?? 0) : 0;

        $completed = false;
        /*
         * Only a connector that can be told where to restart may be sliced.
         *
         * Handing over is meaningless to one that cannot resume: the next job begins
         * the catalogue again, so the walk loops over its opening pages and never
         * ends. Relograde did exactly that. Its own paging is fixed now, but the
         * guard stays for any connector that cannot yet resume — CodesWholesale has
         * no credentials to verify against, so it must not be sliced on a guess.
         * Those run to completion in one job instead, bounded by the job timeout.
         */
        $canSlice = ! method_exists($connector, 'supportsResume') || $connector->supportsResume();
        $deadline = $canSlice ? microtime(true) + $this->sliceSeconds() : INF;
        $ranOut    = false;

        // A few examples to put in the alert. Capped, because the point is to show
        // someone what arrived, not to reproduce the catalogue in a notification.
        $newProductNames = [];

        try {
            foreach ($connector->getCatalog($this->filters) as $product) {
                // Checked before the write, not after, so a slice never stops with a
                // product half-stored.
                if (microtime(true) > $deadline) {
                    $ranOut = true;

                    break;
                }

                $stats['total']++;

                try {
                    $createdBefore = $stats['created'];

                    $this->upsert($product, $fx, $stats, $runId);

                    if ($stats['created'] > $createdBefore && count($newProductNames) < 5) {
                        $newProductNames[] = $product->name;
                    }

                    /*
                     * A heartbeat, every hundred products.
                     *
                     * A walk this size writes one log row per slice and nothing in
                     * between, so from outside there is no way to tell a run that is
                     * working slowly from one that has hung. Kept in the cache rather
                     * than the database: it is overwritten constantly and none of its
                     * history is worth keeping.
                     */
                    if ($stats['total'] % 100 === 0) {
                        $this->recordProgress($connector, $runId, $importedBefore + $stats['total']);
                    }
                } catch (Throwable $e) {
                    // One malformed product must not abort the whole catalog.
                    $stats['skipped']++;
                    Log::warning('[SYNC] Skipped a product that could not be stored.', [
                        'supplier' => $this->supplierKey,
                        'sku'      => $product->supplierSku,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }

            $completed = ! $ranOut;
        } catch (SupplierRateLimitException $e) {
            /*
             * Back-pressure, not a failure. Whatever was written stays.
             *
             * A fresh job is dispatched from the page the walk reached rather than
             * this one being released. Releasing re-ran the same job, and the walk
             * inside it always began at page one, so a rate-limited supplier
             * re-imported its opening pages over and over: Keybin spent six hours
             * covering about two percent of its catalogue before dying on the retry
             * deadline. Carrying the position forward is what makes the resume real.
             *
             * Recorded as 'skipped' rather than 'failed' so the sync log reflects a
             * pause instead of an error someone needs to investigate.
             */
            // A connector that cannot resume must not be handed a page to restart
            // from, because it would ignore it and begin the catalogue again.
            $resumeFrom = ($canSlice && method_exists($connector, 'catalogPosition'))
                ? $connector->catalogPosition()
                : null;

            $this->finishLog(
                $syncLog,
                'skipped',
                'Paused at the rate limit after '.$stats['total'].' product(s)'
                    .($resumeFrom ? '; resuming from page '.$resumeFrom : '').'.',
                $stats
            );

            Log::info("[SYNC] {$this->supplierKey} hit its rate limit after {$stats['total']} product(s).", [
                'resume_from' => $resumeFrom,
                'retry_after' => $e->retryAfterSeconds,
            ]);

            if ($resumeFrom !== null) {
                self::dispatch($this->supplierKey, $this->continuationFilters($connector, $resumeFrom, $runId, $walkedFromStart))
                    ->delay(now()->addSeconds(max(5, $e->retryAfterSeconds)));
            } else {
                $this->releaseAndStartNext($marker);
            }

            return;
        } catch (Throwable $e) {
            $this->finishLog($syncLog, 'failed', $e->getMessage(), $stats);

            $this->releaseAndStartNext($marker);

            $alerts->catalogSyncFailed($this->supplierKey, $e->getMessage());

            Log::error("[SYNC] {$this->supplierKey} catalog sync failed.", ['error' => $e->getMessage()]);

            return;
        }

        if ($ranOut) {
            $resumeFrom = method_exists($connector, 'catalogPosition')
                ? $connector->catalogPosition()
                : null;

            $this->finishLog(
                $syncLog,
                'skipped',
                'Handed over after '.$stats['total'].' product(s)'
                    .($resumeFrom ? '; continuing from page '.$resumeFrom : '').'.',
                $stats
            );

            Log::info("[SYNC] {$this->supplierKey} filled a slice and handed over.", [
                'imported'    => $stats['total'],
                'resume_from' => $resumeFrom,
            ]);

            if ($resumeFrom !== null) {
                self::dispatch($this->supplierKey, $this->continuationFilters($connector, $resumeFrom, $runId, $walkedFromStart));
            } else {
                $this->releaseAndStartNext($marker);
            }

            return;
        }

        /*
         * An absent offer is only evidence of removal once the whole walk is done,
         * and only if that walk started at the beginning.
         *
         * A walk resumed from page nine has never looked at pages one to eight.
         * Retiring what it did not see would delete everything the earlier slices
         * imported, which is the resume feature turning into catalogue deletion.
         */
        // The walk is done. Nothing to hand over, so the supplier is free again.
        $this->releaseAndStartNext($marker);

        /*
         * A walk that saw nothing at all is not evidence the catalogue is empty — it
         * is indistinguishable, from here, from a connector whose HTTP call failed
         * outright. attempt() swallows that failure into null, and getCatalog() reads
         * null the same as "no more pages", so a Cloudflare block or a dropped auth
         * token looks exactly like a walk that finished having genuinely found
         * nothing. That mistake retired every offer this supplier had — not once but
         * several times across Keybin, Reloadly, Relograde and Zendit — because
         * "finished, saw zero" was treated the same as "finished, walked the whole
         * catalogue". A walk that imported nothing is required to leave stock alone;
         * only one that actually saw at least one product may retire what it did not.
         */
        $sawAnything = ($importedBefore + $stats['total']) > 0;

        $retired = ($walkedFromStart && $sawAnything) ? $this->retireOffersOutsideRun($runId) : 0;

        if (! $walkedFromStart) {
            Log::info("[SYNC] {$this->supplierKey} finished a walk that began partway through; nothing retired, since it never saw the earlier pages.");
        } elseif (! $sawAnything) {
            Log::warning("[SYNC] {$this->supplierKey} finished a walk that saw zero products; nothing retired, since that is far more likely a failed request than an empty catalogue.");
        }

        $this->finishLog(
            $syncLog,
            'success',
            sprintf(
                '%d product(s) in this slice: %d new, %d updated, %d skipped, %d retired.',
                $stats['total'], $stats['created'], $stats['updated'], $stats['skipped'], $retired
            ),
            $stats
        );

        $alerts->supplierRecovered($this->supplierKey);

        // New stock is revenue sitting unlisted until somebody looks at it, and the
        // count was previously only written to a log line nobody reads. Raised as
        // information rather than a warning, because nothing is wrong.
        if ($stats['created'] > 0) {
            $alerts->newProductsAvailable($this->supplierKey, $stats['created'], $newProductNames);
        }

        Log::info("[SYNC] {$this->supplierKey} catalog sync complete.", $stats + ['retired' => $retired]);
    }

    /** Why an offer with no stated currency is held back. Matched on, so fixed text. */
    private const NO_CURRENCY_REASON = 'The supplier did not state a currency for this product.';

    /**
     * Store one product, creating the unified row on first sight.
     *
     * @return int|null the offer id, or null when the product cannot be identified
     */
    private function upsert(SupplierProductData $product, CurrencyConverter $fx, array &$stats, string $runId): ?int
    {
        $storeCategory = StoreCategory::classify($product);

        /*
         * A card's identity is its brand, so two suppliers naming the same brand
         * differently ("Roblox" vs "Roblox Card") must still collide on the same
         * unified_key. StoreCategory::brandFrom() reads the canonical brand off the
         * title against the known-brand list rather than trusting each supplier's
         * own free-text brand field. It only recognises card-like categories, so a
         * game or piece of software falls straight through to the supplier's brand
         * (or name) exactly as before.
         */
        $brand = StoreCategory::brandFrom($product->name, $storeCategory) ?: ($product->brand ?: $product->name);

        if (trim($brand) === '' || trim($product->supplierSku) === '') {
            $stats['skipped']++;

            return null;
        }

        // One catalogue row per real product. Two suppliers offering the same item
        // resolve to the same unified_key and therefore the same row; each gets its
        // own offer below.
        [$visibility, $visibilityNote] = StoreCategory::storefrontVisibility($storeCategory, $product->region, $product->brand ?: $product->name);

        // Null when image_url itself is already landscape, or no landscape
        // alternative exists in the gallery — the card partial falls back to
        // image_url in that case, so there's nothing to store.
        $cardImageUrl = ImageOrientation::firstLandscape(
            array_filter([$product->imageUrl, ...$product->gallery])
        );
        $cardImageUrl = $cardImageUrl === $product->imageUrl ? null : $cardImageUrl;

        $catalogProduct = Product::firstOrCreate(
            [
                /*
                 * Identity depends on what kind of product this is. A card is its
                 * brand and its amount; a game is its title. Using the brand for
                 * both put every Paradox Steam title on one row, because Keybin
                 * reports the publisher as the brand of a game.
                 */
                'unified_key' => Product::identityFor(
                    $storeCategory,
                    $brand,
                    $product->name,
                    $product->region,
                    $product->platform,
                    $product->faceValue,
                    $product->faceValueCurrency
                ),
            ],
            [
                // Slug must be unique and is generated from the name when absent,
                // so it is left to the model rather than set from a supplier SKU
                // that only means something to one supplier.
                //
                // Some suppliers send a bare brand name with the amount only in
                // the face-value columns below, never in the title itself — a
                // shopper reading "Roblox" has no idea which card that is.
                'name'                => Product::withDenomination($product->name, $product->faceValue, $product->faceValueCurrency),
                // Imagery and copy for the storefront. Only what the supplier actually
                // sent: a product without them still sells, it just shows as text.
                'image_url'           => $product->imageUrl,
                'card_image_url'      => $cardImageUrl,
                'gallery'             => $product->gallery ?: null,
                'video_url'           => $product->videoUrl,
                'description'         => $product->description,
                'requirements'        => $product->requirements,
                'restrictions'        => $product->restrictions,
                'publisher'           => $product->publisher,
                'release_date'        => $product->releaseDate ? substr($product->releaseDate, 0, 10) : null,
                'is_preorder'         => $product->isPreorder,
                /*
                 * A card states its own brand even when the supplier does not send
                 * one, so it is read from the name. A game's brand is its publisher,
                 * which is left blank rather than guessed: "Risk of Rain 2 Steam Key"
                 * is not a Steam product, it is a game delivered through Steam.
                 */
                'brand_slug'          => $product->brand ?: StoreCategory::brandFrom($product->name, $storeCategory),
                'brand_name'          => $product->brand ?: ($product->publisher ?: StoreCategory::brandFrom($product->name, $storeCategory)),
                'platform'            => $product->platform,
                'region_code'         => $product->region,
                'product_type'        => $product->productType,
                // The supplier's own wording, kept as it arrived.
                'category'            => $product->productType,
                // And the storefront's own, from the seven the client set out. Two of
                // them may only be sold worldwide redeemable, so anything region
                // locked is catalogued with the reason it cannot be listed rather
                // than being silently dropped or quietly sold.
                'store_category'        => $storeCategory,
                // Vault Finder's Platform/Type facets — see ProductTagger for why
                // this can't just read the `platform` column directly.
                'tags'                  => \App\Services\Catalog\ProductTagger::tagsForAttributes(
                    $product->platform,
                    Product::withDenomination($product->name, $product->faceValue, $product->faceValueCurrency),
                    $storeCategory
                ),
                // Storefront only. Nothing here restricts a marketplace listing —
                // the client was explicit on 24 Aug that G2G, G2A and Eneba carry
                // whatever we choose to sell there.
                'storefront_visibility' => $visibility,
                'storefront_note'       => $visibilityNote,
                'face_value_amount'   => $product->faceValue,
                'face_value_currency' => $product->faceValueCurrency,
                // A range card's floor and ceiling — null/null/false for the
                // ordinary fixed-value product, which is every card until Reloadly.
                'face_value_min'      => $product->faceValueMin,
                'face_value_max'      => $product->faceValueMax,
                'is_selectable_value' => $product->isSelectableValue,
                'price_amount'        => $product->costPrice,
                'price_currency'      => $product->currency,
                'is_stocked'          => $product->inStock,
                'is_available'        => $product->inStock,
                'sync_seen'           => 1,
                'media_source'        => $product->imageUrl ? \App\Services\Catalog\MediaRequirements::SOURCE_SUPPLIER : null,
            ]
        );

        if ($catalogProduct->wasRecentlyCreated) {
            \App\Services\Catalog\MediaRequirements::refresh($catalogProduct);
        }

        /*
         * Fill in media the product does not have yet.
         *
         * firstOrCreate only writes on creation, so a catalogue imported before this
         * existed would never gain artwork however many times it re-synced. That is
         * exactly what happened: the first run after adding these columns left every
         * one of thirty-five thousand products with no image.
         *
         * Only empty fields are filled. A supplier re-sending the same artwork should
         * not overwrite a description someone has edited by hand, and `is_edited`
         * marks a product as manually curated.
         */
        /*
         * Release status is refreshed every sync, unlike the media below.
         *
         * A pre-order becomes an ordinary product the day it launches, and that is the
         * moment the storefront has to start selling it normally and the reservations
         * behind it become fulfillable. Treating it as write-once would leave a
         * released title sitting in the pre-order section forever.
         */
        if (! $catalogProduct->wasRecentlyCreated
            && ((bool) $catalogProduct->is_preorder !== $product->isPreorder || $catalogProduct->release_date === null)) {
            $catalogProduct->forceFill([
                'is_preorder'  => $product->isPreorder,
                'release_date' => $product->releaseDate ? substr($product->releaseDate, 0, 10) : $catalogProduct->release_date,
            ])->saveQuietly();
        }

        if (! $catalogProduct->wasRecentlyCreated && ! $catalogProduct->is_edited) {
            $media = array_filter([
                'image_url'       => $product->imageUrl,
                'gallery'         => $product->gallery ?: null,
                'video_url'       => $product->videoUrl,
                'description'     => $product->description,
                'requirements'    => $product->requirements,
                'restrictions'    => $product->restrictions,
                'publisher'       => $product->publisher,
            ], fn ($value, $field) => $value !== null && blank($catalogProduct->{$field}), ARRAY_FILTER_USE_BOTH);

            // Checked against the raw column, not the card_image_url accessor: the
            // accessor falls back to image_url whenever the column itself is blank,
            // so blank($catalogProduct->card_image_url) would never be true once a
            // product has any image_url at all, and this backfill would never run.
            if ($cardImageUrl !== null && blank($catalogProduct->getRawOriginal('card_image_url'))) {
                $media['card_image_url'] = $cardImageUrl;
            }

            if ($media !== []) {
                $catalogProduct->forceFill($media + [
                    // Where it came from, which is what says whether it meets the
                    // 4K brief or is a supplier thumbnail to be replaced later.
                    'media_source' => \App\Services\Catalog\MediaRequirements::SOURCE_SUPPLIER,
                ])->saveQuietly();
            }

            /*
             * The same backfill, for a range card's ceiling.
             *
             * A product row created before this column was populated — every
             * Reloadly RANGE card imported before today — would otherwise carry its
             * floor price forever and never pick up the real range, however many
             * times it re-syncs, for the same reason the media above needed this.
             */
            if ($product->isSelectableValue && $catalogProduct->face_value_max === null) {
                $catalogProduct->forceFill([
                    'face_value_min'      => $product->faceValueMin,
                    'face_value_max'      => $product->faceValueMax,
                    'is_selectable_value' => true,
                ])->saveQuietly();
            }

            /*
             * The face value itself, kept in sync on every re-import rather than
             * only backfilled when blank.
             *
             * A product row can already hold a face value computed from the wrong
             * source field — Zendit's row before commit 1320109 stored `price`,
             * not `sendBenefits` — so waiting for the column to be empty would
             * never correct it, however many times it re-syncs. Only a comparison
             * against the freshly computed value catches that.
             */
            if ($product->faceValue !== null) {
                $currentAmount = $catalogProduct->face_value_amount !== null
                    ? (float) $catalogProduct->face_value_amount
                    : null;

                if ($currentAmount !== (float) $product->faceValue
                    || $catalogProduct->face_value_currency !== $product->faceValueCurrency
                ) {
                    $catalogProduct->forceFill([
                        'face_value_amount'   => $product->faceValue,
                        'face_value_currency' => $product->faceValueCurrency,
                    ])->saveQuietly();
                }
            }

            if ($catalogProduct->tags === null) {
                $catalogProduct->forceFill([
                    'tags' => \App\Services\Catalog\ProductTagger::tagsFor($catalogProduct),
                ])->saveQuietly();
            }

            \App\Services\Catalog\MediaRequirements::refresh($catalogProduct->refresh());
        }

        $existing = SupplierProductOffer::where('supplier_key', $this->supplierKey)
            ->where('supplier_sku', $product->supplierSku)
            ->first();

        $attributes = [
            'product_id'         => $catalogProduct->id,
            'cost_price'         => $product->costPrice,
            'currency'           => $product->currency,
            // Null when the rate is unknown — the offer is stored, but stays out of
            // cross-currency comparison rather than being priced by guesswork.
            //
            // The null check is not decoration. toUsd() is typed to a string, so a
            // supplier product with no stated currency threw here, was caught as
            // "could not be stored", and the product was dropped from the catalogue
            // altogether. The intent was always to keep the offer and leave only the
            // converted figure unknown.
            'cost_price_usd'     => $product->currency === null
                ? null
                : $fx->toUsd($product->costPrice, $product->currency),
            'stock_available'    => $product->inStock,
            'stock_quantity'     => $product->stockQuantity,
            'last_synced_at'     => now(),
            // Stamped so retirement can tell "this walk saw it" from "this walk has
            // not reached it yet", which a timestamp cannot do across slices.
            'last_sync_run'      => $runId,
        ];

        // An offer nobody can price is kept, and stopped.
        //
        // Visible in the catalogue so it can be chased with the supplier, but never
        // selected for fulfilment: buying it would mean deciding for ourselves what
        // currency the price is in, which is the one thing this system does not do.
        // The pause is lifted by the same rule once the supplier states a currency,
        // and an operator's own pause is left alone.
        if ($product->currency === null) {
            $attributes['is_paused']     = true;
            $attributes['paused_reason'] = self::NO_CURRENCY_REASON;
        } elseif ($existing && $existing->paused_reason === self::NO_CURRENCY_REASON) {
            $attributes['is_paused']     = false;
            $attributes['paused_reason'] = null;
        }

        if ($existing) {
            $existing->update($attributes);
            $stats['updated']++;

            return $existing->id;
        }

        $offer = SupplierProductOffer::create($attributes + [
            'supplier_key' => $this->supplierKey,
            'supplier_sku' => $product->supplierSku,
        ]);

        $stats['created']++;

        return $offer->id;
    }

    /**
     * Remember a supplier that wanted to walk while another was walking.
     *
     * A plain list rather than a job queued with a delay: a delay is a guess at how
     * long the current walk will take, and Keybin's takes hours some days and
     * minutes on others.
     */
    public static function queueBehind(string $supplierKey): void
    {
        $pending = Cache::get('sync:pending', []);

        if (! in_array($supplierKey, $pending, true)) {
            $pending[] = $supplierKey;
            Cache::put('sync:pending', $pending, now()->addHours(12));
        }
    }

    /**
     * Let go of the supplier, and start whoever was waiting.
     *
     * Called from every path that ends a walk, including the failures, so the queue
     * behind it cannot stall on a run that died or found nothing.
     */
    private function releaseAndStartNext(string $marker): void
    {
        Cache::forget($marker);

        // Only if it is still ours. A lapsed marker may have been taken by someone
        // else while this walk was busy, and clearing it blindly would let a third
        // supplier start alongside them.
        if (Cache::get('sync:walking') === $this->supplierKey) {
            Cache::forget('sync:walking');
        }

        Cache::forget('sync:progress:'.$this->supplierKey);

        $pending = Cache::get('sync:pending', []);
        $next    = array_shift($pending);

        if ($next === null) {
            return;
        }

        Cache::put('sync:pending', $pending, now()->addHours(12));

        Log::info("[SYNC] {$this->supplierKey} finished; starting {$next} next.");

        self::dispatch($next);
    }

    /** Where this walk has got to, for anything watching from outside. */
    private function recordProgress($connector, string $runId, int $imported): void
    {
        Cache::put('sync:progress:'.$this->supplierKey, [
            'run_id'   => $runId,
            'imported' => $imported,
            'page'     => method_exists($connector, 'catalogPosition') ? $connector->catalogPosition() : null,
            'at'       => now()->toDateTimeString(),
        ], now()->addHours(6));
    }

    /**
     * What the next slice needs to carry on the same walk.
     *
     * A page is enough for a supplier with one flat catalogue. Zendit is three
     * catalogues behind one connector, and a page alone sent every continuation back
     * to the wrong place, so a connector may describe its own position instead.
     */
    private function continuationFilters($connector, int $resumeFrom, string $runId, bool $walkedFromStart): array
    {
        $position = method_exists($connector, 'resumeFilters')
            ? $connector->resumeFilters()
            : ['start_page' => $resumeFrom];

        return $position + [
            'run_id'            => $runId,
            'walked_from_start' => $walkedFromStart,
            // The continuation is the same walk, so it inherits the right to run.
            'holds_lock'        => true,
        ] + $this->filters;
    }

    /**
     * Mark offers this supplier no longer lists as out of stock.
     *
     * They are kept rather than deleted: order history references them, and a
     * product that comes back should not lose its identity in the meantime.
     */
    private function retireOffersOutsideRun(string $runId): int
    {
        return SupplierProductOffer::where('supplier_key', $this->supplierKey)
            ->where('stock_available', true)
            ->where(fn ($q) => $q->whereNull('last_sync_run')->orWhere('last_sync_run', '!=', $runId))
            ->update(['stock_available' => false, 'last_synced_at' => now()]);
    }

    private function finishLog(SyncLog $log, string $status, string $message, array $stats): void
    {
        $log->update([
            'status'        => $status,
            'message'       => $message,
            'total_count'   => $stats['total'],
            'created_count' => $stats['created'],
            'updated_count' => $stats['updated'],
            'skipped_count' => $stats['skipped'],
            'completed_at'  => now(),
        ]);
    }
}
