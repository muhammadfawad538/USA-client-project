<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One movement of value on a gift card.
 *
 * `balance_after` is recorded alongside the amount rather than derived. A dispute
 * about a gift card is a dispute about money already taken, and being able to show
 * what the balance was at each step is the difference between answering it and
 * arguing about it.
 */
class GiftCardMovement extends Model
{
    public const TYPE_ISSUE  = 'issue';
    public const TYPE_REDEEM = 'redeem';
    public const TYPE_REFUND = 'refund';
    public const TYPE_ADJUST = 'adjust';

    protected $fillable = [
        'gift_card_id', 'type', 'amount', 'balance_after', 'description', 'reference',
    ];

    protected $casts = ['amount' => 'decimal:2', 'balance_after' => 'decimal:2'];

    public function giftCard(): BelongsTo
    {
        return $this->belongsTo(GiftCard::class);
    }
}
