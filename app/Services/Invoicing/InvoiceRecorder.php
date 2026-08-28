<?php

namespace App\Services\Invoicing;

use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Records invoices, converting each into NZD at the rate that applied on the day.
 *
 * The conversion happens once, when the invoice is recorded, and the rate is stored
 * on the row. Reports then read a fixed number rather than recalculating, so a total
 * produced today still matches the same total produced next month.
 */
class InvoiceRecorder
{
    public function __construct(private readonly TaxFxService $fx)
    {
    }

    /**
     * Stock bought from a supplier.
     */
    public function supplierPurchase(
        string $supplier,
        string $externalId,
        float $amount,
        ?string $currency,
        Carbon $issuedAt,
        ?string $orderReference = null,
        array $meta = []
    ): Invoice {
        return $this->record(
            Invoice::TYPE_SUPPLIER_PURCHASE,
            $supplier,
            $externalId,
            $amount,
            $currency,
            $issuedAt,
            $orderReference,
            $meta
        );
    }

    /**
     * Funds added to a supplier wallet.
     */
    public function walletTopUp(
        string $supplier,
        string $externalId,
        float $amount,
        ?string $currency,
        Carbon $issuedAt,
        array $meta = []
    ): Invoice {
        return $this->record(
            Invoice::TYPE_WALLET_TOPUP,
            $supplier,
            $externalId,
            $amount,
            $currency,
            $issuedAt,
            null,
            $meta
        );
    }

    /**
     * Commission or fees charged by a marketplace.
     *
     * G2G issues sellers a monthly tax invoice for its commission; G2A deducts a
     * per-sale fee. Both are deductible costs, so recording them keeps the tax
     * figures honest — gross sales without them overstate income.
     */
    public function marketplaceFee(
        string $marketplace,
        string $externalId,
        float $amount,
        ?string $currency,
        Carbon $issuedAt,
        ?string $orderReference = null,
        array $meta = []
    ): Invoice {
        return $this->record(
            Invoice::TYPE_MARKETPLACE_FEE,
            $marketplace,
            $externalId,
            $amount,
            $currency,
            $issuedAt,
            $orderReference,
            $meta
        );
    }

    /**
     * Our record of a sale to a buyer.
     *
     * Recorded, not issued. The marketplace is the merchant of record and sends the
     * buyer their own receipt; this exists so the sale appears in our books.
     */
    public function consumerSale(
        string $marketplace,
        string $externalId,
        float $amount,
        ?string $currency,
        Carbon $issuedAt,
        ?string $orderReference = null,
        array $meta = []
    ): Invoice {
        return $this->record(
            Invoice::TYPE_CONSUMER,
            $marketplace,
            $externalId,
            $amount,
            $currency,
            $issuedAt,
            $orderReference,
            $meta
        );
    }

    /**
     * Store an invoice, converted at the rate published for its own date.
     *
     * updateOrCreate on (source, external_id) so re-polling a supplier — which the
     * plan requires, because some invoices appear days after the order — refreshes
     * the record instead of duplicating it.
     */
    private function record(
        string $type,
        string $source,
        string $externalId,
        float $amount,
        ?string $currency,
        Carbon $issuedAt,
        ?string $orderReference,
        array $meta
    ): Invoice {
        // A currency the supplier did not state stays unknown. The invoice is still
        // recorded — losing the row entirely would hide money that moved — but it
        // carries no NZD figure, so it is flagged and left out of the totals until
        // someone resolves it. Converting it on an assumption is what over-reports
        // income.
        $currency = $currency === null ? null : (strtoupper(trim($currency)) ?: null);

        $conversion = $this->fx->toNzd($amount, $currency);

        if ($conversion === null) {
            Log::warning('[INVOICE] Recorded without an NZD figure.', [
                'source'   => $source,
                'currency' => $currency ?? 'unstated',
                'reason'   => $currency === null ? 'no currency stated' : 'no published rate',
            ]);
        }

        return Invoice::updateOrCreate(
            ['source' => $source, 'external_id' => $externalId],
            [
                'type'            => $type,
                'order_reference' => $orderReference,
                'issued_at'       => $issuedAt,
                'amount'          => $amount,
                'currency'        => $currency,
                'amount_nzd'      => $conversion['amount_nzd'] ?? null,
                'fx_rate'         => $conversion['fx_rate'] ?? null,
                'fx_source'       => $conversion['fx_source'] ?? null,
                'fx_rate_at'      => $conversion['fx_rate_at'] ?? null,
                'status'          => Invoice::STATUS_DOWNLOADED,
                'meta'            => $meta,
            ]
        );
    }

    /**
     * Fill in NZD figures for invoices recorded while no rate was available.
     *
     * Uses today's published rate, which is not the rate that applied on the
     * invoice date — so this is a fallback for gaps, not the normal path, and the
     * stored fx_rate_at makes clear which is which.
     */
    public function backfillMissingConversions(): int
    {
        $filled = 0;

        foreach (Invoice::missingConversion()->cursor() as $invoice) {
            $conversion = $this->fx->toNzd($invoice->amount, $invoice->currency);

            if ($conversion === null) {
                continue;
            }

            $invoice->forceFill($conversion)->save();
            $filled++;
        }

        return $filled;
    }
}
