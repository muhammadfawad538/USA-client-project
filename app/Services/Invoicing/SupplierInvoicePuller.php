<?php

namespace App\Services\Invoicing;

use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Exceptions\SupplierException;
use App\Services\Suppliers\SupplierRegistry;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pulls invoices from the suppliers and records them against our own books.
 *
 * Every connector already knows how to list its invoices; nothing was calling it,
 * so the figures only existed at the supplier. This is the piece that brings them
 * in on a schedule.
 *
 * Reads only. It cannot spend money — the connectors' invoice endpoints are GETs
 * and there is no purchase path anywhere in here.
 */
class SupplierInvoicePuller
{
    public function __construct(
        private readonly SupplierRegistry $registry,
        private readonly InvoiceRecorder $recorder,
    ) {
    }

    /**
     * Pull for every configured supplier.
     *
     * One supplier failing must not stop the others: a wallet that cannot be read
     * today is a gap in one column, but an exception here would leave every later
     * supplier unpulled and the gap would be silent.
     *
     * @return array<string, array{recorded: int, failed: bool, message: ?string}>
     */
    public function pullAll(CarbonInterface $from, CarbonInterface $to): array
    {
        $results = [];

        foreach ($this->registry->configured() as $key => $connector) {
            $results[$key] = $this->pullOne($connector, $from, $to);
        }

        return $results;
    }

    /**
     * @return array{recorded: int, failed: bool, message: ?string}
     */
    public function pullOne(SupplierConnector $connector, CarbonInterface $from, CarbonInterface $to): array
    {
        $key = $connector->key();

        try {
            $invoices = $connector->getInvoices($from, $to);
        } catch (SupplierException $e) {
            // Not configured, or rate limited. Both need someone to act rather than
            // being swallowed as an empty result that looks like "no invoices".
            Log::warning('[INVOICE PULL] '.$key.' could not be read: '.$e->getMessage());

            return ['recorded' => 0, 'failed' => true, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            Log::error('[INVOICE PULL] '.$key.' failed: '.$e->getMessage());

            return ['recorded' => 0, 'failed' => true, 'message' => $e->getMessage()];
        }

        // An empty list from a supplier that could not be read is not "no invoices",
        // it is "we do not know". Reporting it as success would leave a hole in the
        // books that only shows up when the figures are reconciled.
        if ($invoices === [] && method_exists($connector, 'lastReadFailed') && $connector->lastReadFailed()) {
            Log::warning('[INVOICE PULL] '.$key.' returned nothing because the read failed, not because there were no invoices.');

            return [
                'recorded' => 0,
                'failed'   => true,
                'message'  => 'could not be read; this is not the same as having no invoices',
            ];
        }

        $recorded = 0;

        foreach ($invoices as $invoice) {
            if (trim((string) $invoice->invoiceId) === '') {
                continue;
            }

            // Recorded by (source, external_id), so pulling the same window twice
            // updates the row rather than creating a second one. That matters
            // because the schedule deliberately overlaps its windows -- true for
            // either branch below, since both ultimately call
            // InvoiceRecorder::record()'s own updateOrCreate.
            //
            // A connector reporting isWalletTopUp (Zendit's own CREDIT
            // transactions) is our own money moving into the wallet, not stock
            // bought -- recorded as a wallet top-up so it never inflates
            // supplier-purchase expenses, and kept out of the download-file
            // attempt below, since a top-up has no document to fetch.
            if ($invoice->isWalletTopUp) {
                $recordedInvoice = $this->recorder->walletTopUp(
                    supplier: $key,
                    externalId: $invoice->invoiceId,
                    amount: $invoice->amount,
                    currency: $invoice->currency,
                    issuedAt: $invoice->issuedAt,
                    meta: array_filter(['pulled_at' => now()->toDateTimeString()]),
                );

                $recorded++;

                continue;
            }

            $recordedInvoice = $this->recorder->supplierPurchase(
                supplier: $key,
                externalId: $invoice->invoiceId,
                amount: $invoice->amount,
                currency: $invoice->currency,
                issuedAt: $invoice->issuedAt,
                orderReference: $invoice->orderReference,
                meta: array_filter(['pulled_at' => now()->toDateTimeString()]),
                downloadUrl: $invoice->downloadUrl,
            );

            // Best-effort, right away: most invoices will already be
            // downloadable the moment they are recorded. A failure here
            // leaves the row PENDING/FAILED for a human or a later retry to
            // pick up -- it must never stop the rest of this supplier's
            // invoices, or the others in pullAll(), from being recorded.
            if ($recordedInvoice->download_url !== null && $recordedInvoice->file_path === null) {
                try {
                    $this->recorder->downloadFile($recordedInvoice);
                } catch (Throwable $e) {
                    Log::warning('[INVOICE PULL] '.$key.' invoice file could not be downloaded: '.$e->getMessage());
                }
            }

            $recorded++;
        }

        if ($recorded > 0) {
            Log::info('[INVOICE PULL] Recorded '.$recorded.' invoice(s) from '.$key.'.');
        }

        return ['recorded' => $recorded, 'failed' => false, 'message' => null];
    }
}
