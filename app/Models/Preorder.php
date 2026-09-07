<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A reservation on a title that has not launched.
 *
 * Holds the price it was taken at, because a pre-order's whole promise is today's
 * price for tomorrow's release. Repricing at launch would break the only thing the
 * customer actually agreed to.
 */
class Preorder extends Model
{
    public const STATUS_RESERVED  = 'reserved';
    public const STATUS_READY     = 'ready';
    public const STATUS_FULFILLED = 'fulfilled';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'reference', 'customer_id', 'product_id', 'quantity',
        'unit_price', 'currency', 'status', 'released_at', 'fulfilled_at',
    ];

    protected $casts = [
        'unit_price'   => 'decimal:2',
        'released_at'  => 'datetime',
        'fulfilled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $preorder) => $preorder->reference ??= 'PRE-'.strtoupper(Str::random(8)));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function total(): float
    {
        return round((float) $this->unit_price * $this->quantity, 2);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_READY     => __('Released, ready to complete'),
            self::STATUS_FULFILLED => __('Delivered'),
            self::STATUS_CANCELLED => __('Cancelled'),
            default                => __('Reserved'),
        };
    }
}
