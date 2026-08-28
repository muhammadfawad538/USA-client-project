<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'product_id',
        'product_slug',
        'product_name',
        'brand',
        'product_type',
        'region',
        'redeem_type',
        'amount',
        'price_currency',
        'single_price_amount',
        'total_price_amount',
        'total_price_vat',
        'total_price_incl_vat',
        'face_value_amount',
        'face_value_currency',
        'lines_completed',
        'provider_response',
    ];

    protected $casts = [
        'provider_response' => 'array',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function lines()
    {
        return $this->hasMany(OrderLine::class);
    }
}