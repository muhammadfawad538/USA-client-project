<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A DV gift card.
 *
 * Redeemable only in our own shop, which is what makes it ours rather than a supplier
 * product. The code itself is never stored: it is a bearer instrument, so a copy of
 * this table should not be enough to spend every card.
 */
class GiftCard extends Model
{
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_SPENT     = 'spent';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'code_hash', 'code_last_four', 'initial_balance', 'balance', 'currency',
        'purchased_by', 'claimed_by', 'status', 'expires_at',
        'recipient_name', 'recipient_email', 'gift_message',
    ];

    protected $casts = [
        'initial_balance' => 'decimal:2',
        'balance'         => 'decimal:2',
        'expires_at'      => 'datetime',
    ];

    public function movements(): HasMany
    {
        return $this->hasMany(GiftCardMovement::class);
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'claimed_by');
    }

    /** Whether this card can pay for anything right now. */
    public function isSpendable(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && (float) $this->balance > 0
            && ! $this->hasExpired();
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Enough of the code to recognise a card without being able to spend it. */
    public function maskedCode(): string
    {
        return 'DV-••••-'.$this->code_last_four;
    }
}
