<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A supplier wallet balance as of the last check.
 *
 * Named for the record rather than the reading, because
 * `App\Services\Suppliers\Data\SupplierBalance` is the value object a connector
 * returns and the two would otherwise be easy to confuse.
 */
class SupplierBalanceRecord extends Model
{
    protected $table = 'supplier_balances';

    protected $fillable = [
        'supplier_key',
        'currency',
        'amount',
        'is_sandbox',
        'checked_at',
    ];

    protected $casts = [
        'amount'     => 'decimal:4',
        'is_sandbox' => 'boolean',
        'checked_at' => 'datetime',
    ];

    public function scopeForSupplier(Builder $query, string $supplierKey): Builder
    {
        return $query->where('supplier_key', $supplierKey);
    }

    /**
     * Whether this reading is old enough to distrust.
     *
     * The hourly check keeps these fresh; anything much older means the check has
     * been failing, and a stale balance shown as current is how a wallet runs dry
     * without anybody noticing.
     */
    public function isStale(int $hours = 6): bool
    {
        return $this->checked_at === null || $this->checked_at->lt(now()->subHours($hours));
    }

    public function displayName(): string
    {
        return ucfirst($this->supplier_key);
    }
}
