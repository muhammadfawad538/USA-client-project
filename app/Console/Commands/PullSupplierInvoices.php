<?php

namespace App\Console\Commands;

use App\Services\Invoicing\SupplierInvoicePuller;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Console\Command;

/**
 * Brings supplier invoices in on a schedule.
 *
 * Every connector could already list its invoices and nothing called it, so the
 * figures existed only at the supplier and the NZD reporting had a hole in it.
 *
 * Reads only — there is no purchase path in this command or anything it calls.
 */
class PullSupplierInvoices extends Command
{
    protected $signature = 'suppliers:pull-invoices
                            {--supplier= : Pull only this supplier}
                            {--days=7 : How many days back to pull}';

    protected $description = 'Pull invoices from the suppliers and record them in NZD';

    public function handle(SupplierRegistry $registry, SupplierInvoicePuller $puller): int
    {
        $connectors = $registry->configured();

        if ($only = $this->option('supplier')) {
            $connectors = array_filter($connectors, fn (SupplierConnector $c) => $c->key() === $only);

            if (empty($connectors)) {
                $this->error("No configured supplier named '{$only}'.");

                return self::FAILURE;
            }
        }

        if (empty($connectors)) {
            $this->warn('No configured suppliers to pull from.');

            return self::SUCCESS;
        }

        /*
         * The window deliberately overlaps previous runs.
         *
         * Suppliers backdate invoices and settle them late, so a window that starts
         * exactly where the last one ended misses anything that arrived after we
         * looked. Re-reading is free: invoices are recorded by (source, external_id),
         * so a second sighting updates the row rather than double-counting it.
         */
        $days = max(1, (int) $this->option('days'));
        $from = now()->subDays($days)->startOfDay();
        $to   = now()->endOfDay();

        $this->info(sprintf('Pulling invoices from %s to %s.', $from->toDateString(), $to->toDateString()));

        $rows     = [];
        $failures = 0;

        foreach ($connectors as $key => $connector) {
            $result = $puller->pullOne($connector, $from, $to);

            $rows[] = [
                $connector->displayName(),
                $result['failed'] ? '—' : $result['recorded'],
                $result['failed'] ? 'failed: '.$result['message'] : 'ok',
            ];

            if ($result['failed']) {
                $failures++;
            }
        }

        $this->table(['Supplier', 'Invoices', 'Status'], $rows);

        // A partial pull is reported as a failure so the scheduler surfaces it,
        // rather than a silent gap in the books that nobody notices until the
        // figures are being reconciled.
        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
