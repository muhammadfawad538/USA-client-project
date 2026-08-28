<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A basket.
 *
 * Keyed by session first and owned by a customer second, because a shopper fills a
 * basket before deciding whether to register. Signing in adopts whatever they already
 * had rather than throwing it away, which is the difference between a sale and an
 * abandoned cart.
 */
class Cart extends Model
{
    protected $fillable = ['session_token', 'customer_id'];

    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function itemCount(): int
    {
        return (int) $this->items()->sum('quantity');
    }

    /**
     * What the basket comes to.
     *
     * Only sums lines sharing one currency. A basket holding two currencies has no
     * single total, and inventing one by converting at a rate we may not hold is the
     * one thing not to do with a number a customer is about to pay.
     */
    public function total(): ?float
    {
        $currencies = $this->items->pluck('currency')->unique();

        if ($currencies->count() > 1) {
            return null;
        }

        return round($this->items->sum(fn (CartItem $item) => $item->unit_price * $item->quantity), 2);
    }

    public function currency(): ?string
    {
        return $this->items->pluck('currency')->unique()->count() === 1
            ? $this->items->first()?->currency
            : null;
    }
}
