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
