<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's Vault subscription.
 *
 * No payment gateway is wired up yet: this row is a state (active/cancelled/
 * expired plus a billing period), not a charge. Perks are looked up from
 * config/subscriptions.php by tier, never duplicated onto this row, so changing
 * a tier's perks does not require touching every existing subscription.
 */
class Subscription extends Model
{
    public const TIER_SILVER = 'silver';

    public const TIER_GOLD = 'gold';

    public const TIER_DIAMOND = 'diamond';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'customer_id', 'tier', 'status', 'price_amount', 'currency',
        'current_period_starts_at', 'current_period_ends_at', 'cancelled_at',
    ];

    protected $casts = [
        'price_amount'             => 'decimal:2',
        'current_period_starts_at' => 'datetime',
        'current_period_ends_at'   => 'datetime',
        'cancelled_at'             => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function storeCredits(): HasMany
    {
        return $this->hasMany(StoreCredit::class);
    }

    public function perkClaims(): HasMany
    {
        return $this->hasMany(SubscriptionPerkClaim::class);
    }

    /** Active and, if it has a period end, not past it. */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->current_period_ends_at === null || $this->current_period_ends_at->isFuture());
    }

    /** This tier's perks, from config/subscriptions.php. */
    public function perks(): array
    {
        return config('subscriptions.tiers.'.$this->tier, []);
    }
}
