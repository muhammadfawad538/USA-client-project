<?php

namespace App\Models;

use App\Services\Suppliers\Data\DeliveredItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What was actually delivered to a buyer for an order.
 *
 * Stored per delivered item rather than as a code on the order, because one order
 * can deliver several items and each may arrive in a different form.
 */
class OrderDelivery extends Model
{
    protected $table = 'order_deliveries';

    protected $fillable = [
        'marketplace',
        'order_reference',
        'product_id',
        'delivery_type',
        'delivery_value',
        'delivery_hash',
        'delivery_meta',
        'supplier_key',
        'supplier_reference',
        'delivered_at',
    ];

    protected $casts = [
        'delivery_meta' => 'array',
        'delivered_at'  => 'datetime',
    ];

    /**
     * The delivered value is what the buyer paid for. Keeping it out of the default
     * serialisation means it cannot leak into an API response or a log line by
     * being included in a model dump.
     */
    protected $hidden = ['delivery_value', 'delivery_hash'];

    /**
     * The hash backs the unique index and is derived, never supplied. Setting it
     * here rather than at each call site means no caller can write a row that
     * escapes the duplicate check by omitting it.
     */
    protected static function booted(): void
    {
        static::saving(function (self $delivery) {
            $delivery->delivery_hash = hash('sha256', (string) $delivery->delivery_value);
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function scopeForOrder(Builder $query, string $marketplace, string $reference): Builder
    {
        return $query->where('marketplace', $marketplace)->where('order_reference', $reference);
    }

    /** Rebuild the typed value object from the stored row. */
    public function toDeliveredItem(): DeliveredItem
    {
        return new DeliveredItem(
            value: $this->delivery_value,
            type: $this->delivery_type,
            meta: $this->delivery_meta ?? [],
        );
    }

    /** Safe to show on a dashboard. */
    public function maskedValue(): string
    {
        return $this->toDeliveredItem()->masked();
    }

    /**
     * The delivered value exactly as it must reach the buyer: the code or link,
     * with its PIN appended when the supplier returned one alongside it.
     *
     * Zendit, Reloadly and Relograde's own extractDeliveries() each say in their
     * own docblock that a PIN-voucher is useless without both halves, and each
     * records the PIN in delivery_meta -- but nothing before this read it back
     * out again, so it was captured and then silently never delivered. This is
     * the one place every sender (G2GDeliverySubmitter, ManualFulfilment,
     * G2AReservationService's inventory response) now reads from.
     */
    public function deliveredText(): string
    {
        $pin = trim((string) ($this->delivery_meta['pin'] ?? ''));

        return $pin === '' ? (string) $this->delivery_value : $this->delivery_value."\nPIN: ".$pin;
    }

    /** How this delivery should be described to a person. */
    public function typeLabel(): string
    {
        return [
            DeliveredItem::TYPE_TEXT_CODE      => 'Code',
            DeliveredItem::TYPE_REDEMPTION_URL => 'Redemption link',
            DeliveredItem::TYPE_OAUTH_CALLBACK => 'Account link',
        ][$this->delivery_type] ?? $this->delivery_type;
    }
}
