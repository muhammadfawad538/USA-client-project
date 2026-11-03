<?php

namespace App\Services\Invoicing;

use App\Models\Invoice;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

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
        array $meta = [],
        ?string $downloadUrl = null
    ): Invoice {
        return $this->record(
            Invoice::TYPE_SUPPLIER_PURCHASE,
            $supplier,
            $externalId,
            $amount,
            $currency,
            $issuedAt,
            $orderReference,
            $meta,
            $downloadUrl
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
        ?float $marketplaceFee = null,
        ?float $feeRate = null,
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
            $meta,
            null,
            $marketplaceFee,
            $feeRate
        );
    }

    /**
     * Flag an existing Consumer Sale invoice as needing review when its order
     * becomes cancelled or refunded.
     *
     * Item 1: one shared method called from both the G2G webhook status update
     * and the order sync. Never changes or deletes the record -- only sets
     * needs_review and review_reason. Wrapped by the caller in try/catch that
     * only logs, so this can never break order processing.
     *
     * If no invoice exists for this order, does nothing.
     */
    public function flagNeedsReview(string $marketplace, string $orderId, string $reason): bool
    {
        $invoice = Invoice::where('source', $marketplace)
            ->where('external_id', (string) $orderId)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        if (! $invoice) {
            return false;
        }

        $invoice->update([
            'needs_review'   => true,
            'review_reason'  => $reason,
        ]);

        return true;
    }

    /**
     * Store an invoice, converted at the rate published for its own date.
     *
     * updateOrCreate on (source, external_id) so re-polling a supplier — which the
     * plan requires, because some invoices appear days after the order — refreshes
     * the record instead of duplicating it.
     *
     * Status reflects whether there is an external document to fetch:
     *   - a $downloadUrl means a real document exists somewhere else and has not
     *     been fetched yet -- STATUS_PENDING, resolved by downloadFile() below.
     *   - no $downloadUrl means this row IS the whole record (a manual entry, a
     *     wallet top-up, a marketplace fee with no document) -- STATUS_GENERATED,
     *     since nothing further is ever expected to arrive for it.
     * Re-polling a supplier that previously had no link but now does will move a
     * row from GENERATED back to PENDING, which is correct: a document now exists
     * to go fetch.
     *
     * An invoice already STATUS_DOWNLOADED is the one case this does not
     * recompute: the schedule's deliberately overlapping window (the plan's
     * own "poll and download when available" requirement) means the same
     * invoice is re-pulled on a later run after its file has already been
     * fetched. Confirmed live: recomputing status here unconditionally reset
     * an already-downloaded row back to PENDING every time it was re-pulled,
     * even though file_path was untouched and the file still existed -- the
     * Document column would then show "Pending" forever, hiding a working
     * Download link, since downloadFile() refuses to run again once file_path
     * is set. Once downloaded, status stays downloaded.
     */
    private function record(
        string $type,
        string $source,
        string $externalId,
        float $amount,
        ?string $currency,
        Carbon $issuedAt,
        ?string $orderReference,
        array $meta,
        ?string $downloadUrl = null,
        ?float $marketplaceFee = null,
        ?float $feeRate = null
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

        $existingStatus = Invoice::where('source', $source)->where('external_id', $externalId)->value('status');

        $status = $existingStatus === Invoice::STATUS_DOWNLOADED
            ? Invoice::STATUS_DOWNLOADED
            : ($downloadUrl !== null ? Invoice::STATUS_PENDING : Invoice::STATUS_GENERATED);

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
                'status'          => $status,
                // file_path is deliberately left out of this array -- it is
                // never set here, only by downloadFile() on success, so
                // updateOrCreate() already leaves an existing one untouched.
                'download_url'    => $downloadUrl,
                'meta'            => $meta,
                'marketplace_fee' => $marketplaceFee,
                'fee_rate'        => $feeRate,
            ]
        );
    }

    /**
     * Fetch a pending invoice's own document and store it, so "download to
     * the dashboard" (the plan's own requirement) means an admin-gated file
     * this app actually holds, not a link that may have already expired by
     * the time someone clicks it.
     *
     * A plain, unauthenticated GET -- the one thing confirmed generically
     * true of every connector's reported download_url so far (Relograde,
     * Reloadly, Zendit, Keybin). If a future supplier's link genuinely needs
     * its own auth header, that is a real, connector-specific fact to
     * confirm before assuming this method covers it; nothing here guesses
     * at one.
     */
    public function downloadFile(Invoice $invoice): bool
    {
        if ($invoice->download_url === null || $invoice->file_path !== null) {
            return false;
        }

        try {
            $response = Http::timeout(30)->get($invoice->download_url);
        } catch (Throwable $e) {
            Log::warning('[INVOICE] Could not download invoice file.', [
                'invoice_id' => $invoice->id,
                'source'     => $invoice->source,
                'error'      => $e->getMessage(),
            ]);

            $invoice->update(['status' => Invoice::STATUS_FAILED]);

            return false;
        }

        if (! $response->successful() || $response->body() === '') {
            $invoice->update(['status' => Invoice::STATUS_FAILED]);

            return false;
        }

        $extension = match (true) {
            str_contains((string) $response->header('Content-Type'), 'pdf') => 'pdf',
            str_contains((string) $response->header('Content-Type'), 'png') => 'png',
            str_contains((string) $response->header('Content-Type'), 'jpeg') => 'jpg',
            default => 'bin',
        };

        // Sanitised: external_id is third-party data and must never be trusted
        // as a safe path segment (a slash or ".." in it must not escape the
        // invoices directory).
        $safeId = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $invoice->external_id) ?? 'unknown';
        $path = sprintf('invoices/%s/%s.%s', $invoice->source, $safeId, $extension);

        // The fetch itself already succeeded at this point -- a local storage
        // fault (permissions, disk full) is a different failure from "the
        // supplier's link didn't work" but must still land the invoice on
        // FAILED rather than silently crashing out of PENDING with no status
        // update at all, which would abandon it with no visible reason why.
        try {
            Storage::disk('local')->put($path, $response->body());
        } catch (Throwable $e) {
            Log::error('[INVOICE] Fetched the document but could not store it.', [
                'invoice_id' => $invoice->id,
                'source'     => $invoice->source,
                'error'      => $e->getMessage(),
            ]);

            $invoice->update(['status' => Invoice::STATUS_FAILED]);

            return false;
        }

        $invoice->update(['file_path' => $path, 'status' => Invoice::STATUS_DOWNLOADED]);

        return true;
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

    /**
     * Attach a document an operator uploaded by hand -- G2A's and G2G's own
     * documented path for this is a human contacting Seller Support (G2A) or
     * reading a monthly email (G2G), never an API response, so there is
     * nothing to fetch. This is the manual equivalent of downloadFile()'s
     * success branch: once a real document is in hand, the invoice is
     * genuinely DOWNLOADED, not a bare book entry (GENERATED) any more.
     *
     * Same storage convention as downloadFile() (invoices/{source}/{id}.ext
     * on the local disk, admin-gated download route), so both paths produce
     * an invoice indistinguishable to the rest of the screen once attached.
     */
    public function attachUploadedFile(Invoice $invoice, UploadedFile $file): void
    {
        $safeId = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $invoice->external_id) ?? 'unknown';
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin'));
        $path = sprintf('invoices/%s/%s.%s', $invoice->source, $safeId, $extension);

        Storage::disk('local')->put($path, file_get_contents($file->getRealPath()));

        $invoice->update(['file_path' => $path, 'status' => Invoice::STATUS_DOWNLOADED]);
    }
}
