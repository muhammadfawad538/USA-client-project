<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one supplier charges for one unified product.
 */
class SupplierProductOffer extends Model
{
    protected $table = 'supplier_product_offers';

    protected $fillable = [
        'product_id',
        'supplier_key',
        'supplier_sku',
        'cost_price',
        'currency',
        'cost_price_usd',
        'stock_available',
        'stock_quantity',
        'is_paused',
        'paused_reason',
        'last_synced_at',
        'last_sync_run',
    ];

    protected $casts = [
        'cost_price'      => 'float',
        'cost_price_usd'  => 'float',
        'stock_available' => 'boolean',
        'is_paused'       => 'boolean',
        'stock_quantity'  => 'integer',
        'last_synced_at'  => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * Offers that may actually be bought from right now.
     *
     * Paused offers are excluded here rather than at the call sites, so a supplier
     * suspended by a risk postback cannot be routed to by code that forgot to check.
     */
    public function scopeRoutable(Builder $query): Builder
    {
        return $query->where('stock_available', true)->where('is_paused', false);
    }
}
