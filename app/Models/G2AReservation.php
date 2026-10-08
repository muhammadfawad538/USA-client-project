<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A stock reservation G2A asked DigVault (the merchant) to hold -- the
 * inbound Merchant API contract, not the outbound Import API. See
 * G2AReservationService for the actual reserve/renew/release/confirm logic;
 * this is just the row it reads and writes.
 */
class G2AReservation extends Model
{
    protected $table = 'g2a_reservations';

    public const STATUS_RESERVED  = 'reserved';
    public const STATUS_RELEASED  = 'released';
    public const STATUS_EXPIRED   = 'expired';
    public const STATUS_CONFIRMED = 'confirmed';

    protected $fillable = [
        'reservation_id',
        'status',
        'items',
        'expires_at',
        'g2a_order_id',
    ];

    protected $casts = [
        'items'      => 'array',
        'expires_at' => 'datetime',
    ];

    public function scopeStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Whether this reservation can still be acted on (renewed, released, confirmed). */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_RESERVED && ! $this->isExpired();
    }
}
