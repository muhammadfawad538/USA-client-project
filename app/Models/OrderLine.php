<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderLine extends Model
{
    protected $fillable = [
        'order_item_id',
        'tag',
        'status',
        'voucher_code',
        'voucher_serial',
        'token',
        'voucher_expiry',
        'provider_response',
    ];

    protected $casts = [
        'provider_response' => 'array',
        'voucher_expiry' => 'datetime',
    ];

    public function item()
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}