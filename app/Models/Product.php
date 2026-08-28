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
     * Reads from the loaded relation when there is one, so a list of a thousand
     * products does not run a thousand queries to price itself.
     */
    public function bestOffer(): ?SupplierProductOffer
    {
        $offers = $this->relationLoaded('supplierOffers')
            ? $this->supplierOffers->where('stock_available', true)->where('is_paused', false)
            : $this->liveOffers()->get();

        return $offers->sortBy('cost_price')->first();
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

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function g2gMapping(): HasOne
    {
        return $this->hasOne(G2GProductMapping::class);
    }
}