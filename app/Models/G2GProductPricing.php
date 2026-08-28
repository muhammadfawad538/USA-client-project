<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class G2GProductPricing extends Model
{
    protected $table = 'g2g_product_pricings';

    protected $fillable = [
        'product_id',
        'currency',
        'recommended_price',
        'last_transaction_price',
        'lowest_prices',
        'query_attributes'
    ];

    protected $casts = [
        'lowest_prices'    => 'array',
        'query_attributes' => 'array',
    ];
}