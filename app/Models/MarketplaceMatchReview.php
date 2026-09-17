<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product waiting for someone to map it to a marketplace by hand.
 *
 * Kept per marketplace: the same product can be mapped on G2G and still need work
 * on G2A, and the marketplaces name things differently enough that one queue for all
 * of them would be misleading.
 */
class MarketplaceMatchReview extends Model
{
    protected $table = 'marketplace_match_reviews';

    public const STATUS_PENDING  = 'pending';
    public const STATUS_RESOLVED = 'resolved';

    protected $fillable = [
        'marketplace',
        'product_id',
        'product_name',
        'parsed_brand',
        'parsed_region',
        'best_score',
        'best_candidate_id',
        'best_candidate_name',
        'runner_up_name',
        'candidate_count',
        'reason',
        'status',
    ];

    protected $casts = [
        'best_score'      => 'float',
        'candidate_count' => 'integer',
    ];

    protected $attributes = [
        'marketplace' => MarketplaceOrder::MARKETPLACE_G2G,
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function scopeForMarketplace(Builder $query, string $marketplace): Builder
    {
        return $query->where('marketplace', $marketplace);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Reviews whose product hasn't been deleted, and hasn't been explicitly turned
     * off for this marketplace since it was queued for review.
     *
     * Most pending reviews have no Marketplace Listings decision yet -- matching
     * runs ahead of that choice, not after it -- so "no listing row" stays included.
     * What this drops is the two kinds of stale clutter the review screen otherwise
     * accumulates forever: a product deleted from the catalogue entirely (an
     * orphaned row with nothing left to map), and one an operator has since
     * switched off in Marketplace Listings, for which a manual mapping is no longer
     * asked for.
     */
    public function scopeForActiveProduct(Builder $query, string $marketplace): Builder
    {
        return $query
            ->whereHas('product')
            ->whereDoesntHave('product.marketplaceListings', function (Builder $listing) use ($marketplace) {
                $listing->forMarketplace($marketplace)->where('is_enabled', false);
            });
    }

    /**
     * Whether the matcher had nothing to work with.
     *
     * Worth separating on screen from a product that had candidates and scored badly:
     * for G2G it usually means the brand is past the thousand-brand listing cap, so
     * no amount of tuning will find it and only a manual mapping will.
     */
    public function hadNoCandidates(): bool
    {
        return (int) $this->candidate_count === 0;
    }
}
