<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'trx',
        'reference',
        'type',
        'state',
        'payment_status',
        'order_status',
        'is_balance_payment',
        'downloaded',
        'price_currency',
        'price_amount',
        'price_vat',
        'price_incl_vat',
        'price_fx',
        'provider_created_at',
        'provider_response',
        'sync_seen',
    ];

    protected $casts = [
        'provider_response' => 'array',
        'is_balance_payment' => 'boolean',
        'downloaded' => 'boolean',
        'sync_seen' => 'boolean',
        'provider_created_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function histories()
    {
        return $this->hasMany(OrderStatusHistory::class);
    }
}