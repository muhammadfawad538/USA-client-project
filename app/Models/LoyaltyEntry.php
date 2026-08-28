<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One movement of DV Gold.
 *
 * Earnings carry their own remaining balance and expiry, because the client's policy
 * expires points six months from when they were earned rather than from the account's
 * last activity.
 */
class LoyaltyEntry extends Model
{
    public const TYPE_EARN   = 'earn';
    public const TYPE_REDEEM = 'redeem';
    public const TYPE_EXPIRE = 'expire';
    public const TYPE_ADJUST = 'adjust';

    protected $fillable = [
        'customer_id', 'type', 'points', 'points_remaining',
        'expires_at', 'description', 'reference',
    ];

    protected $casts = ['expires_at' => 'datetime'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Earnings that still have points on them and have not expired. */
    public function scopeSpendable(Builder $query): Builder
    {
        return $query
            ->where('type', self::TYPE_EARN)
            ->where('points_remaining', '>', 0)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function scopeForCustomer(Builder $query, int $customerId): Builder
    {
        return $query->where('customer_id', $customerId);
    }
}
