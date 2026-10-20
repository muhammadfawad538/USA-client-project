<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Services\Invoicing\InvoiceRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Retries fetching an invoice's own document when it was not available (or
 * failed to fetch) the first time -- the plan's "poll and download when
 * available" requirement, for the case the daily supplier pull's own
 * best-effort attempt does not cover.
 *
 * suppliers:pull-invoices already retries automatically for any invoice
 * still inside its own lookback window (re-pulling the same external_id
 * re-attempts the download), but that window is finite (--days, 7 by
 * default): an invoice whose document only becomes available later than
 * that would otherwise sit PENDING or FAILED forever, with no further
 * automatic attempt, until a human clicked "Retry" on the dashboard. This
 * closes that gap generically, independent of age.
 *
 * Reads only — downloadFile() is a plain GET against a URL the invoice
 * already carries; there is no purchase or write path anywhere in here.
 */
class RetryInvoiceDownloads extends Command
{
    protected $signature = 'invoices:retry-downloads
                            {--limit=100 : Stop after attempting this many invoices}';

    protected $description = 'Retry fetching the document for any invoice still PENDING or FAILED';

    public function handle(InvoiceRecorder $recorder): int
    {
        $invoices = Invoice::query()
            ->whereIn('status', [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])
            ->whereNotNull('download_url')
            ->whereNull('file_path')
            ->orderBy('issued_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        if ($invoices->isEmpty()) {
            $this->info('Nothing to retry — every invoice with a document link is already downloaded.');

            return self::SUCCESS;
        }

        $succeeded = 0;
        $failed = 0;

        foreach ($invoices as $invoice) {
            // downloadFile() already catches its own fetch/storage failures
            // and marks the row FAILED -- this is defence against anything
            // it does not (a genuinely unexpected exception), so that one
            // invoice's fault never abandons the rest of the batch with no
            // record of what happened to them either.
            try {
                $ok = $recorder->downloadFile($invoice);
            } catch (Throwable $e) {
                Log::error('[INVOICE RETRY] Unexpected error retrying invoice '.$invoice->id.': '.$e->getMessage());
                $ok = false;
            }

            $ok ? $succeeded++ : $failed++;
        }

        $this->info(sprintf(
            'Retried %d invoice(s): %d downloaded, %d still unavailable.',
            $invoices->count(),
            $succeeded,
            $failed
        ));

        return self::SUCCESS;
    }
}
