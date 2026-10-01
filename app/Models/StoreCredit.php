<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One grant of subscription store credit.
 *
 * Mirrors LoyaltyEntry: each grant carries its own remaining amount and expiry,
 * because credit expires three months after it was granted, not three months
 * after the account was last active.
 */
class StoreCredit extends Model
{
    public const SOURCE_SIGNUP = 'subscription_signup';

    public const SOURCE_MONTHLY = 'subscription_monthly';

    /** Granted by redeeming a fixed DV Gold points milestone -- see LoyaltyLedger::redeemMilestone(). */
    public const SOURCE_LOYALTY_REDEMPTION = 'loyalty_redemption';

    /** Granted by hand from the admin panel -- a goodwill or support correction, not an automatic perk. */
    public const SOURCE_ADMIN_GRANT = 'admin_grant';

    protected $fillable = [
        'customer_id', 'subscription_id', 'amount', 'amount_remaining',
        'currency', 'source', 'expires_at',
    ];

    protected $casts = [
        'amount'           => 'decimal:2',
        'amount_remaining' => 'decimal:2',
        'expires_at'       => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** Grants that still hold value and have not expired. */
    public function scopeSpendable(Builder $query): Builder
    {
        return $query
            ->where('amount_remaining', '>', 0)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function scopeForCustomer(Builder $query, int $customerId): Builder
    {
        return $query->where('customer_id', $customerId);
    }
}
