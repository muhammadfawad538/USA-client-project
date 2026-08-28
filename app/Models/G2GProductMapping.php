<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class G2GProductMapping extends Model
{
    protected $table = 'g2g_product_mappings';

    protected $fillable = [
        'product_id',
        'g2g_product_id',
        'attribute_group_id',
        'attribute_id',
        'g2g_offer_id',
        'g2g_inventory_id',
        'g2g_category_id',
        'profit_margin',
        'status',
        'error',
        'supplier_cost',
        'face_value_currency',
        'face_value_amount',
        'price_amount',
        'price_amount_in_payment_currency',
        'markup_percentage_stored',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function g2gProduct(): BelongsTo
    {
        return $this->belongsTo(G2GProduct::class, 'g2g_product_id', 'product_id');
    }
}