<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    protected $table = 'invoices';

    /** Stock bought from a supplier. Money out. */
    public const TYPE_SUPPLIER_PURCHASE = 'supplier_purchase';

    /** Funds added to a supplier wallet. Money out. */
    public const TYPE_WALLET_TOPUP = 'wallet_topup';

    /**
     * A sale to a buyer. Money in.
     *
     * This is our own record of the sale, not a document we send anyone. On a
     * marketplace sale the marketplace is the merchant of record and issues the
     * buyer's receipt itself — we never see the buyer's payment details. Issuing a
     * second invoice for the same transaction would double-count it at tax time.
     *
     * When the Phase 3 storefront exists, DigVault *is* the seller there, and that
     * is the point at which a buyer-facing document becomes ours to produce.
     */
    public const TYPE_CONSUMER = 'consumer';

    /**
     * Commission and fees the marketplace charges us. Money out.
     *
     * Not in the client's original list of three, but needed: G2G emails sellers a
     * tax invoice for its commission monthly, and G2A deducts roughly 9.9% + €0.40
     * per key. Those are deductible costs, and a tax report that counts gross sales
     * without them overstates income.
     */
    public const TYPE_MARKETPLACE_FEE = 'marketplace_fee';

    public const STATUS_PENDING    = 'pending';
    public const STATUS_DOWNLOADED = 'downloaded';
    public const STATUS_GENERATED  = 'generated';
    public const STATUS_FAILED     = 'failed';

    protected $fillable = [
        'type',
        'source',
        'external_id',
        'order_reference',
        'issued_at',
        'amount',
        'currency',
        'amount_nzd',
        'fx_rate',
        'fx_source',
        'fx_rate_at',
        'status',
        'needs_review',
        'review_reason',
        'marketplace_fee',
        'fee_rate',
        'net_payout',
        'file_path',
        'download_url',
        'meta',
    ];

    protected $casts = [
        'issued_at'      => 'datetime',
        'fx_rate_at'     => 'datetime',
        'amount'         => 'float',
        'amount_nzd'     => 'float',
        'fx_rate'        => 'float',
        'marketplace_fee'=> 'float',
        'fee_rate'       => 'float',
        'net_payout'     => 'float',
        'needs_review'   => 'boolean',
        'meta'           => 'array',
    ];

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopeBetween(Builder $query, $from, $to): Builder
    {
        return $query->whereBetween('issued_at', [$from, $to]);
    }

    /** Invoices we could not convert, so they are visible rather than silently wrong. */
    public function scopeMissingConversion(Builder $query): Builder
    {
        return $query->whereNull('amount_nzd');
    }

    public function wasConverted(): bool
    {
        return $this->amount_nzd !== null;
    }

    /**
     * How the conversion should read on the invoice, so the figure can be checked.
     *
     * e.g. "50.00 EUR to 91.23 NZD at 1.82460 (RBNZ, 7 Aug 2026)"
     */
    public function conversionNote(): string
    {
        if (! $this->wasConverted()) {
            return sprintf('%s %s — no published rate available for conversion.', number_format($this->amount, 2), $this->currency);
        }

        return sprintf(
            '%s %s to %s NZD at %s (%s, %s)',
            number_format($this->amount, 2),
            strtoupper($this->currency),
            number_format($this->amount_nzd, 2),
            rtrim(rtrim(number_format($this->fx_rate, 5, '.', ''), '0'), '.'),
            $this->fx_source ?? 'unknown source',
            $this->fx_rate_at?->format('j M Y') ?? 'undated'
        );
    }

    /**
     * Money out (what we paid) versus money in (what we earned).
     *
     * A wallet top-up is deliberately not an expense, on the client's point of
     * 24 Aug: moving your own money into a supplier's wallet is a prepayment, not a
     * cost. It becomes a cost when stock is actually bought with it, and counting
     * both would claim the same money twice.
     *
     * Top-ups are still recorded, because they are how you prove the cash moved and
     * reconcile a wallet balance. They simply do not belong in a deductible total.
     */
    public function isExpense(): bool
    {
        return in_array($this->type, [
            self::TYPE_SUPPLIER_PURCHASE,
            self::TYPE_MARKETPLACE_FEE,
        ], true);
    }

    /** Money moved into a supplier wallet, held there until stock is bought. */
    public function isPrepayment(): bool
    {
        return $this->type === self::TYPE_WALLET_TOPUP;
    }
}
