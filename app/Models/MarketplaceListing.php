<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Whether a product is on sale on a given marketplace, and whether it should be.
 */
class MarketplaceListing extends Model
{
    protected $table = 'marketplace_listings';

    public const MARKETPLACE_G2G = 'g2g';
    public const MARKETPLACE_G2A = 'g2a';

    public const STATUS_NOT_LISTED = 'not_listed';
    public const STATUS_LISTED     = 'listed';
    public const STATUS_FAILED     = 'failed';
    public const STATUS_PAUSED     = 'paused';

    protected $fillable = [
        'product_id',
        'marketplace',
        'is_enabled',
        'status',
        'external_offer_id',
        'external_product_id',
        'listed_price',
        'listed_currency',
        'last_pushed_at',
        'last_error',
    ];

    protected $casts = [
        'is_enabled'     => 'boolean',
        'listed_price'   => 'float',
        'last_pushed_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function scopeForMarketplace(Builder $query, string $marketplace): Builder
    {
        return $query->where('marketplace', strtolower($marketplace));
    }

    /** Products cleared to be pushed to a marketplace. */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_enabled', true);
    }

    /**
     * Whether this product may be pushed to this marketplace right now.
     *
     * Absence of a record counts as "no". Listing has to be turned on
     * deliberately; nothing is opted in by default.
     */
    public static function allows(int $productId, string $marketplace): bool
    {
        return static::where('product_id', $productId)
            ->forMarketplace($marketplace)
            ->enabled()
            ->where('status', '!=', self::STATUS_PAUSED)
            ->exists();
    }
}
