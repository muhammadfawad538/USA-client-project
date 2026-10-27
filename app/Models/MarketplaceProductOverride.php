<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A mapping an operator made by hand, for one product on one marketplace.
 *
 * This is the primary way products reach G2G, not a fallback. G2G will only list a
 * thousand brands per service, so brands past that point — Aircash, Paysafecard,
 * Netflix — cannot be found by listing at all, and G2G abbreviates besides (NFLX for
 * Netflix), which no name scoring maps reliably.
 *
 * The same product will map differently on each marketplace, and the marketplaces
 * match differently too: G2G needs an exact product id, while G2A and Eneba match on
 * a search string. Both are recorded rather than one being assumed.
 */
class MarketplaceProductOverride extends Model
{
    protected $table = 'marketplace_product_overrides';

    /** Pin an exact marketplace product id. What G2G needs. */
    public const METHOD_PRODUCT_ID = 'product_id';

    /** Match on a text search. How G2A and Eneba work. */
    public const METHOD_SEARCH = 'search';

    protected $fillable = [
        'marketplace',
        'product_id',
        'g2g_product_id',
        'g2g_product_name',
        'locked_category',
        'locked_region',
        'locked_platform',
        'locked_value',
        'locked_value_currency',
        'match_method',
        'search_term',
        'manual_price',
        'manual_price_currency',
        'created_by',
        'note',
    ];

    protected $casts = [
        'locked_value' => 'decimal:2',
        'manual_price' => 'decimal:2',
    ];

    protected $attributes = [
        'marketplace'  => MarketplaceOrder::MARKETPLACE_G2G,
        'match_method' => self::METHOD_PRODUCT_ID,
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function scopeForMarketplace(Builder $query, string $marketplace): Builder
    {
        return $query->where('marketplace', $marketplace);
    }

    /**
     * The attributes an operator pinned, ready to apply over a resolved match.
     *
     * Only the ones actually set are returned. A null means "whatever the match
     * resolved"; a value means someone decided, and that decision wins — which is
     * the whole point, since they are on that screen because the automatic answer
     * was wrong.
     *
     * @return array<string, mixed>
     */
    public function lockedAttributes(): array
    {
        return array_filter([
            'category'       => $this->locked_category,
            'region'         => $this->locked_region,
            'platform'       => $this->locked_platform,
            'value'          => $this->locked_value,
            'value_currency' => $this->locked_value_currency,
        ], fn ($v) => $v !== null && $v !== '');
    }

    public function hasLockedAttributes(): bool
    {
        return $this->lockedAttributes() !== [];
    }

    /** How this mapping should be described on screen. */
    public function methodLabel(): string
    {
        return $this->match_method === self::METHOD_SEARCH
            ? 'Text search: '.$this->search_term
            : 'Pinned product: '.($this->g2g_product_name ?: $this->g2g_product_id);
    }
}
