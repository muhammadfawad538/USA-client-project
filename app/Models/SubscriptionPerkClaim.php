<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Records that a one-time subscription perk (the Gold/Diamond DV Gift Card) has
 * been claimed, so it cannot be claimed twice against the same subscription.
 */
class SubscriptionPerkClaim extends Model
{
    public const PERK_GIFT_CARD = 'gift_card';

    protected $fillable = ['subscription_id', 'perk_type', 'gift_card_id', 'claimed_at'];

    protected $casts = ['claimed_at' => 'datetime'];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function giftCard(): BelongsTo
    {
        return $this->belongsTo(GiftCard::class);
    }
}
