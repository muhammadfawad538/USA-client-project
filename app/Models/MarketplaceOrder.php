<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order placed on a marketplace.
 *
 * Not G2G's — the same row shape serves G2A and anything integrated later, with
 * `marketplace` saying which one it came from. The marketplace's own reference is
 * unique only within that marketplace, so the pair is what identifies an order.
 */
class MarketplaceOrder extends Model
{
    protected $table = 'marketplace_orders';

    public const MARKETPLACE_G2G = 'g2g';
    public const MARKETPLACE_G2A = 'g2a';

    protected $fillable = [
        'marketplace',
        'order_id',
        'seller_store_name',
        'seller_id',
        'buyer_id',
        'order_status',
        'order_payment_status',
        'amount',
        'unit_price',
        'currency',
        'offer_currency',
        'checkout_currency',
        'currency_unresolved',
        'commission_fee',
        'commission_fee_rate',
        'offer_service_type',
        'purchased_qty',
        'delivered_qty',
        'refunded_qty',
        'defected_qty',
        'replacement_qty',
        'product_id',
        'offer_id',
        'api_created_at',
        'api_updated_at',
    ];

    protected $casts = [
        'currency_unresolved'    => 'boolean',
        'api_created_at'         => 'datetime',
        'api_updated_at'         => 'datetime',
        // Not fillable, same as the fulfillment_* columns -- set only from
        // forceFill() in the two places that have actually confirmed payment
        // (G2GWebhookController::processOrderConfirmed(),
        // G2AReservationService's order step), never from request input.
        'payment_confirmed_at'   => 'datetime',
        'fulfillment_held_at'    => 'datetime',
        'commission_fee'      => 'decimal:2',
        'commission_fee_rate' => 'decimal:2',
        'amount'              => 'decimal:2',
        'unit_price'          => 'decimal:2',
    ];

    protected $attributes = [
        'marketplace' => self::MARKETPLACE_G2G,
    ];

    /**
     * What was handed to the buyer.
     *
     * Joined on the marketplace *and* the reference, because the reference alone
     * does not identify an order once there is more than one marketplace.
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(OrderDelivery::class, 'order_reference', 'order_id')
            ->where('order_deliveries.marketplace', $this->marketplace);
    }

    public function scopeForMarketplace(Builder $query, string $marketplace): Builder
    {
        return $query->where('marketplace', $marketplace);
    }

    /** Look an order up the only way that is unambiguous. */
    public function scopeReference(Builder $query, string $marketplace, string $orderId): Builder
    {
        return $query->where('marketplace', $marketplace)->where('order_id', $orderId);
    }

    /** Orders held back because the marketplace never said what currency was paid. */
    public function scopeCurrencyUnresolved(Builder $query): Builder
    {
        return $query->where('currency_unresolved', true);
    }

    /** How the marketplace should be named to a person. */
    public function marketplaceLabel(): string
    {
        return [
            self::MARKETPLACE_G2G => 'G2G',
            self::MARKETPLACE_G2A => 'G2A',
        ][$this->marketplace] ?? strtoupper($this->marketplace);
    }
}
