<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AdminAlert extends Model
{
    protected $table = 'admin_alerts';

    // The conditions plan section 12 requires operators to be told about.
    public const TYPE_ORDER_FAILED        = 'order_failed';
    public const TYPE_ORDER_UNRESOLVED    = 'order_needs_reconciliation';
    public const TYPE_OUT_OF_STOCK        = 'out_of_stock_all_suppliers';
    public const TYPE_SUPPLIER_OUTAGE     = 'supplier_outage';
    public const TYPE_SUPPLIER_RISK       = 'supplier_risk_notification';
    public const TYPE_WALLET_LOW          = 'wallet_balance_low';
    public const TYPE_SYNC_FAILED         = 'catalog_sync_failed';
    public const TYPE_NEW_PRODUCTS        = 'new_products_available';

    public const SEVERITY_CRITICAL = 'critical';
    public const SEVERITY_WARNING  = 'warning';
    public const SEVERITY_INFO     = 'info';

    public const STATUS_OPEN         = 'open';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_RESOLVED     = 'resolved';

    protected $fillable = [
        'type',
        'severity',
        'title',
        'message',
        'context',
        'dedupe_key',
        'occurrences',
        'status',
        'acknowledged_by',
        'acknowledged_at',
        'resolved_at',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'context'         => 'array',
        'occurrences'     => 'integer',
        'acknowledged_at' => 'datetime',
        'resolved_at'     => 'datetime',
        'first_seen_at'   => 'datetime',
        'last_seen_at'    => 'datetime',
    ];

    /** Anything still demanding attention, acknowledged or not. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_OPEN, self::STATUS_ACKNOWLEDGED]);
    }

    public function scopeCritical(Builder $query): Builder
    {
        return $query->where('severity', self::SEVERITY_CRITICAL);
    }

    /**
     * Whether money may be at stake — the alerts that must not wait.
     */
    public function isFinanciallySignificant(): bool
    {
        return in_array($this->type, [
            self::TYPE_ORDER_UNRESOLVED,
            self::TYPE_WALLET_LOW,
            self::TYPE_ORDER_FAILED,
        ], true);
    }
}
