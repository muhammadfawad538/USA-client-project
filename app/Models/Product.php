<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'brand_id',
        'slug',
        'unified_key',
        'platform',
        'region_code',
        'product_type',
        'name',
        'beneficial_currency',
        'is_virtual',
        'is_available',
        'live_feed',
        'list_currency',
        'retail_value',
        'brand_slug',
        'category',
        'redeem_type',
        'brand_name',
        'has_global_reward',
        'price_currency',
        'is_selectable_value',
        'api_response',
        'is_edited',
        'is_uploaded',
        'sync_seen',

        'face_value_currency',
        'face_value_amount',
        'face_value_min',
        'face_value_max',
        'face_value_min_in_payment_currency',
        'face_value_max_in_payment_currency',
        'price_amount',
        'price_amount_in_payment_currency',
        'payment_currency',
        'price_incl_vat',
        'price_incl_vat_in_payment_currency',
        'vat_amount',
        'vat_amount_in_payment_currency',
        'vat_category',
        'fee_variable',
        'fee_fixed',
        'fee_currency',
        'redeem_value',
        'is_stocked',
        'is_variable_product',
        'in_scope',
        'image_url',
        'card_image_url',
        'gallery',
        'video_url',
        'description',
        'requirements',
        'restrictions',
        'publisher',
        'media_status',
        'media_gaps',
        'media_source',
        'media_flagged_at',
        'release_date',
        'is_preorder',
        'store_category',
        'storefront_visibility',
        'storefront_note',
        'tags',
        'is_g2g',
        'g2g_product_id'
    ];

    protected $casts = [
        'is_virtual' => 'boolean',
        'is_available' => 'boolean',
        'live_feed' => 'boolean',
        'has_global_reward' => 'boolean',
        'is_selectable_value' => 'boolean',
        'api_response' => 'array',
        'is_edited' => 'boolean',
        'is_uploaded' => 'boolean',
        'is_stocked' => 'boolean',
        'is_variable_product' => 'boolean',
        'in_scope' => 'boolean',
        'gallery' => 'array',
        'tags' => 'array',
        'is_preorder' => 'boolean',
        'release_date' => 'date',
        'media_flagged_at' => 'datetime',
        'is_g2g' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function ($product) {
            // Only generate a slug when one has not been supplied.
            //
            // This used to fire whenever the name changed, which overwrote the
            // supplier's own slug: Relograde's "aircash-nl-eur-5" became
            // "aircash-5-eur-nl". Imports match on the supplier slug, so on the next
            // run nothing matched and every product was created a second time under
            // a "-1" suffix.
            if (empty($product->slug)) {
                $slug = Str::slug($product->name);
                $originalSlug = $slug;
                $count = 1;

                while (
                    static::where('slug', $slug)
                        ->where('id', '!=', $product->id)
                        ->exists()
                ) {
                    $slug = $originalSlug . '-' . $count++;
                }

                $product->slug = $slug;
            }
        });
    }

    /** Which marketplaces this product is listed on, and whether it should be. */
    public function marketplaceListings(): HasMany
    {
        return $this->hasMany(MarketplaceListing::class, 'product_id');
    }

    /**
     * Every supplier's price and stock for this product.
     *
     * One product, many suppliers — this is what least-cost routing compares.
     */
    public function supplierOffers(): HasMany
    {
        return $this->hasMany(SupplierProductOffer::class, 'product_id');
    }

    /**
     * Offers we could actually buy from right now.
     *
     * The distinction matters on screen as well as in routing: a product whose
     * every supplier has dropped it is not a product we sell, however good its
     * stored details look.
     */
    public function liveOffers(): HasMany
    {
        return $this->supplierOffers()->routable();
    }

    /**
     * The offer a purchase would actually use: cheapest of those still available.
     *
     * Sorted by cost_price_usd, not the raw cost_price -- offers can be quoted in
     * different currencies, and comparing the bare numbers picks whichever happens
     * to have the smaller figure regardless of which is actually cheaper. This is
     * the same normalised column SupplierRoutingEngine::rankedOffers() already
     * sorts by for the real purchase; sourcedCost()/sourcedCurrency() (and so
     * PurchasePreflight's cost check, and every other caller here) must agree with
     * it, or a product can be held as "would lose money" against a cost the actual
     * purchase would never have paid.
     *
     * Reads from the loaded relation when there is one, so a list of a thousand
     * products does not run a thousand queries to price itself.
     */
    public function bestOffer(): ?SupplierProductOffer
    {
        $offers = $this->relationLoaded('supplierOffers')
            ? $this->supplierOffers->where('stock_available', true)->where('is_paused', false)
            : $this->liveOffers()->get();

        return $offers->sortBy('cost_price_usd')->first();
    }

    /**
     * What this product actually costs us, from the offer we would buy.
     *
     * Deliberately not `price_amount`. That column is written by whichever supplier
     * sync last touched the row, so it goes stale the moment an offer is retired —
     * which is how products came to show a cost of zero while their suppliers were
     * quoting real prices. The offers are the truth; this reads them.
     */
    public function sourcedCost(): ?float
    {
        $offer = $this->bestOffer();

        return $offer ? (float) $offer->cost_price : null;
    }

    public function sourcedCurrency(): ?string
    {
        $offer = $this->bestOffer();

        return $offer && $offer->currency ? strtoupper($offer->currency) : null;
    }

    /** Whether anybody is currently selling this to us. */
    public function hasLiveSupply(): bool
    {
        return $this->bestOffer() !== null;
    }

    /**
     * What makes a product itself, decided by what kind of product it is.
     *
     * A denominated product is identified by its brand and its amount: an Amazon
     * £50 UK card is the same thing whoever supplies it, and that is exactly the
     * shared row two suppliers should compete on.
     *
     * A titled product is not. Keybin reports the *publisher* as the brand of a
     * game, so identifying by brand collapsed every Paradox title on Steam GLOBAL
     * into one row — ninety-nine different games behind a row called "Cities:
     * Skylines", priced from 27 cents to 37 euros. Buying it would have routed to
     * whichever was cheapest, which is a customer receiving a different game.
     *
     * So a game or a piece of software is identified by its title, and only the
     * denominated categories keep the brand-and-amount identity.
     */
    public static function identityFor(
        ?string $storeCategory,
        string $brandNormalized,
        ?string $title,
        ?string $region = null,
        ?string $platform = null,
        ?float $faceValue = null,
        ?string $faceValueCurrency = null
    ): string {
        $titled = in_array($storeCategory, [
            \App\Services\Catalog\StoreCategory::GAME_KEYS,
            \App\Services\Catalog\StoreCategory::SOFTWARE,
        ], true);

        if (! $titled) {
            return self::keyFor($brandNormalized, $region, $platform, $faceValue, $faceValueCurrency);
        }

        $normalised = self::normaliseTitle($title, $platform, $region);

        // A title we cannot read is not an identity. Falling back to the brand here
        // would put it straight back in the collapsed row this exists to prevent, so
        // the raw name is used instead: worst case a duplicate row, never a merge.
        return 'title:'.implode('|', [
            $normalised !== '' ? $normalised : strtolower(trim((string) $title)),
            $platform ?: 'ANY',
            $region ?: 'ANY',
        ]);
    }

    /**
     * A title with the supplier's decoration taken off.
     *
     * Suppliers append the platform and region to the name in their own styles —
     * "Cities: Skylines Steam Key GLOBAL" and "Cities: Skylines (PC) - Steam Key -
     * GLOBAL" are one game. Only the parts we already hold as their own fields are
     * removed, plus the word "key"; edition and volume words are deliberately left
     * alone, because a Deluxe Edition really is a different product.
     */
    public static function normaliseTitle(?string $title, ?string $platform = null, ?string $region = null): string
    {
        $value = strtolower(trim((string) $title));

        if ($value === '') {
            return '';
        }

        // Bracketed platform hints, "(PC)" and the like.
        $value = preg_replace('/\((?:pc|mac|linux|xbox[^)]*|ps[45][^)]*|switch|nintendo[^)]*)\)/i', ' ', $value);

        /*
         * Whole words only.
         *
         * str_ireplace() removes the letters wherever they appear, so a region of
         * "DE" turned "BitDefender" into "bit fen r" and a title stopped being an
         * identity at all. Two-letter codes are the dangerous ones and they are
         * exactly what the region field holds.
         */
        foreach (array_filter([$platform, $region]) as $noise) {
            $value = preg_replace('/\b'.preg_quote(strtolower((string) $noise), '/').'\b/', ' ', $value);
        }

        // Store and format words that describe how it is delivered, not what it is.
        $value = preg_replace('/\b(cd ?key|key|steam|origin|uplay|epic games|gog|battle\.net|global|worldwide|row)\b/i', ' ', $value);

        // Punctuation carries no identity: "Cities: Skylines" and "Cities Skylines".
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value);
        $value = trim(preg_replace('/\s+/', ' ', $value));

        /*
         * The region's spelled-out name, but only where a supplier appends it.
         *
         * Suppliers disagree on which form they use — "NBA 2K18 Steam Key EUROPE"
         * and "NBA 2K18 - Steam Key - EU" are one product — so the written name has
         * to go too, or a second game-key supplier would create a duplicate row.
         *
         * Only at the end, though. Plenty of countries are ordinary words: stripping
         * "Turkey" wherever it appeared turned "Turkey Hunting" into "hunting", and
         * destroying a title is far worse than duplicating one.
         */
        if ($region !== null && ! \App\Services\Catalog\Regions::isWorldwide($region)) {
            $name = strtolower(\App\Services\Catalog\Regions::name($region));

            if ($name !== '' && $value !== $name) {
                $value = trim(preg_replace('/\s*'.preg_quote($name, '/').'$/', '', $value));
            }
        }

        return $value;
    }

    /**
     * Build the identity key for a denominated product.
     *
     * Deterministic, so two suppliers describing the same item independently land
     * on the same catalogue row. Face value is part of the identity because a £10
     * and a £50 card of the same brand are different products.
     */
    public static function keyFor(
        string $brandNormalized,
        ?string $region = null,
        ?string $platform = null,
        ?float $faceValue = null,
        ?string $faceValueCurrency = null
    ): string {
        return implode('|', [
            $brandNormalized,
            $region ?: 'ANY',
            $platform ?: 'ANY',
            $faceValue !== null ? number_format($faceValue, 2, '.', '') : 'VAR',
            $faceValueCurrency ? strtoupper($faceValueCurrency) : 'ANY',
        ]);
    }

    /**
     * The name shown to a shopper, with its denomination appended when the
     * supplier's own title left it out.
     *
     * Some suppliers send a bare brand name ("Roblox") with the amount only in
     * the structured face-value columns, never in the title text a shopper
     * actually reads. Rather than guess at a supplier's phrasing, this only adds
     * what is missing: a title that already states the amount is returned
     * exactly as supplied.
     */
    public function displayName(): string
    {
        return self::withDenomination($this->name, $this->face_value_amount, $this->face_value_currency);
    }

    public static function withDenomination(?string $name, string|float|null $faceValue, ?string $faceValueCurrency): string
    {
        $name = trim((string) $name);

        if ($name === '' || $faceValue === null || (float) $faceValue <= 0) {
            return $name;
        }

        $amount = (float) $faceValue;

        // Whatever form a supplier wrote the amount in, "10", "10.00" or "15.5":
        // any of them already states the denomination, so nothing is added.
        $candidates = array_unique(array_filter([
            number_format($amount, 2, '.', ''),
            rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.'),
            number_format($amount, 0, '.', ''),
        ]));

        foreach ($candidates as $candidate) {
            if (preg_match('/\b'.preg_quote($candidate, '/').'\b/', $name)) {
                return $name;
            }
        }

        $amountText = rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
        $currency   = $faceValueCurrency ? strtoupper(trim($faceValueCurrency)) : null;

        return $currency ? $name.' - '.$amountText.' '.$currency : $name.' - '.$amountText;
    }

    /**
     * The trailer as an embeddable player URL, or null when it isn't one.
     *
     * Suppliers send `video_url` as a page link — "youtube.com/watch?v=...",
     * "youtu.be/..." — which is not a URL a browser can put in an <iframe>.
     * Recognised YouTube and Vimeo links are rewritten to their embed form;
     * youtube-nocookie.com specifically, so a product page does not set a
     * YouTube tracking cookie before anyone has chosen to press play. Anything
     * else is null rather than shown as a raw link out of the page.
     */
    public function embeddableVideoUrl(): ?string
    {
        $url = trim((string) $this->video_url);

        if ($url === '') {
            return null;
        }

        if (preg_match('/(?:youtube\.com\/(?:watch\?v=|shorts\/|embed\/)|youtu\.be\/)([\w-]{6,})/i', $url, $m)) {
            return 'https://www.youtube-nocookie.com/embed/'.$m[1];
        }

        if (preg_match('/vimeo\.com\/(?:video\/)?(\d+)/i', $url, $m)) {
            return 'https://player.vimeo.com/video/'.$m[1];
        }

        return null;
    }

    /**
     * "How to redeem" steps for this product, since suppliers almost never send
     * their own activation instructions in structured form (some bury a version
     * inside the free-text description, most send nothing at all).
     *
     * Matched on keywords across platform, brand and name rather than an exact
     * platform list, so "Xbox Live" and "XBOX" both land on the same steps.
     * Falls back to generic digital-code instructions when nothing matches,
     * so the section always has something useful to show.
     *
     * @return array<int, string>
     */
    public function redemptionInstructions(): array
    {
        $haystack = strtolower($this->platform.' '.$this->brand_name.' '.$this->name);

        return match (true) {
            str_contains($haystack, 'steam') => [
                'Log into your Steam account and open the Steam client or steamcommunity.com.',
                'Click your account name in the top right corner, then select "Account details".',
                'Choose "Redeem a Steam Gift Card or Wallet Code".',
                'Enter the code exactly as provided and confirm.',
                'The balance or game is added to your account immediately.',
            ],
            str_contains($haystack, 'psn') || str_contains($haystack, 'playstation') => [
                'Sign in to your PlayStation Network account on your console or at playstation.com.',
                'Go to the PlayStation Store, then select "Redeem Codes" from the menu.',
                'Enter the 12-character code exactly as shown.',
                'Confirm the redemption to add the funds or content to your account.',
            ],
            str_contains($haystack, 'xbox') => [
                'Sign in to your Microsoft account on your Xbox console, Windows PC, or at redeem.microsoft.com.',
                'Select "Use a code" on console, or enter the code directly at redeem.microsoft.com.',
                'Enter the 25-character code exactly as provided.',
                'Confirm to add the balance or content to your account.',
            ],
            str_contains($haystack, 'google play') => [
                'Open the Google Play Store app, or visit play.google.com/redeem.',
                'Tap the menu and select "Redeem code" (or go straight to play.google.com/redeem).',
                'Enter the code exactly as provided.',
                'The balance is added to your Google Play account instantly.',
            ],
            str_contains($haystack, 'apple') || str_contains($haystack, 'itunes') => [
                'Open the App Store on your Apple device, or visit apps.apple.com/redeem.',
                'Tap your profile icon and select "Redeem Gift Card or Code".',
                'Enter the code exactly as provided, or use your camera to scan it.',
                'The balance is added to your Apple Account instantly.',
            ],
            str_contains($haystack, 'nintendo') => [
                'On your Nintendo Switch, open the Nintendo eShop.',
                'Select your user icon, then choose "Redeem Code".',
                'Enter the 16-character download code exactly as provided.',
                'Confirm to add the balance or content to your account.',
            ],
            str_contains($haystack, 'battle.net') => [
                'Log into your Battle.net account or the Battle.net desktop app.',
                'Go to Shop, then select "Redeem Code".',
                'Enter the code exactly as provided and confirm.',
            ],
            str_contains($haystack, 'origin') || str_contains($haystack, 'electronic arts') => [
                'Log into the EA app (or Origin) with your EA Account.',
                'Open "Redeem Product Code" from the account menu.',
                'Enter the code exactly as provided and confirm.',
            ],
            str_contains($haystack, 'microsoft store') || str_contains($haystack, 'microsoft 365') || str_contains($haystack, 'office 365') => [
                'Sign in with your Microsoft account at redeem.microsoft.com or through the Microsoft Store app.',
                'Enter the code exactly as provided.',
                'Confirm to activate the subscription or add the balance to your account.',
            ],
            default => [
                'Locate the code included with your order confirmation.',
                'Sign in to the account or platform this product is for.',
                'Find the "Redeem Code" or "Activate" option, usually under account or wallet settings.',
                'Enter the code exactly as provided, without spaces before or after it.',
                'The balance or content is applied to your account immediately.',
            ],
        };
    }

    /**
     * The thumbnail for a grid/card, not the product page hero.
     *
     * `card_image_url` is only ever set by the supplier sync jobs (see
     * ImageOrientation) when a landscape alternative to image_url was found
     * in the product's gallery. Most products have none, so this falls back
     * to the plain image_url — same image the product page hero uses.
     */
    public function getCardImageUrlAttribute(): ?string
    {
        return $this->attributes['card_image_url'] ?? $this->attributes['image_url'] ?? null;
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function g2gMapping(): HasOne
    {
        return $this->hasOne(G2GProductMapping::class);
    }
}