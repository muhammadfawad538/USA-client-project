<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How dependable a supplier has proven to be.
 */
class SupplierReliability extends Model
{
    protected $table = 'supplier_reliability_stats';

    protected $fillable = [
        'supplier_key',
        'successful_orders',
        'failed_orders',
        'indeterminate_orders',
        'last_success_at',
        'last_failure_at',
    ];

    protected $casts = [
        'successful_orders'    => 'integer',
        'failed_orders'        => 'integer',
        'indeterminate_orders' => 'integer',
        'last_success_at'      => 'datetime',
        'last_failure_at'      => 'datetime',
    ];

    /**
     * Reliability from 0 to 1, used to break price ties.
     *
     * An indeterminate result counts double against the supplier: it not only
     * failed to deliver, it left an order that a human has to go and reconcile.
     *
     * A supplier with no history scores 0.5 — neither trusted nor punished, so a
     * newly added supplier is not locked out of ever being tried.
     */
    public function score(): float
    {
        $attempts = $this->successful_orders + $this->failed_orders + $this->indeterminate_orders;

        if ($attempts === 0) {
            return 0.5;
        }

        $penalty = $this->failed_orders + ($this->indeterminate_orders * 2);

        return max(0.0, min(1.0, ($attempts - $penalty) / $attempts));
    }

    public static function forSupplier(string $supplierKey): self
    {
        return static::firstOrCreate(['supplier_key' => $supplierKey]);
    }

    public function recordSuccess(): void
    {
        $this->increment('successful_orders');
        $this->forceFill(['last_success_at' => now()])->save();
    }

    public function recordFailure(): void
    {
        $this->increment('failed_orders');
        $this->forceFill(['last_failure_at' => now()])->save();
    }

    public function recordIndeterminate(): void
    {
        $this->increment('indeterminate_orders');
        $this->forceFill(['last_failure_at' => now()])->save();
    }
}
