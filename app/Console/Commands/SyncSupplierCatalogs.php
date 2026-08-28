<?php

namespace App\Console\Commands;

use App\Jobs\SyncSupplierCatalogJob;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Console\Command;

/**
 * Kicks off catalog syncs — plan Phase 2a Step 6.
 *
 * Queues by default so a sync of tens of thousands of products does not block the
 * scheduler. --now runs inline, which is what you want when testing a single
 * supplier by hand.
 */
class SyncSupplierCatalogs extends Command
{
    protected $signature = 'suppliers:sync
                            {--supplier= : Sync only this supplier}
                            {--brand= : Restrict to one brand, where the supplier supports it}
                            {--now : Run inline instead of queueing}';

    protected $description = 'Sync supplier catalogs into the unified product tables';

    public function handle(SupplierRegistry $registry): int
    {
        $connectors = $registry->configured();

        if ($only = $this->option('supplier')) {
            if (! $registry->has($only)) {
                $this->error(sprintf('Unknown supplier "%s". Registered: %s', $only, implode(', ', $registry->keys())));

                return self::FAILURE;
            }

            $connector = $registry->get($only);

            if (! $connector->isConfigured()) {
                $this->error(sprintf('Supplier "%s" has no credentials configured.', $only));

                return self::FAILURE;
            }

            $connectors = [$only => $connector];
        }

        if (empty($connectors)) {
            $this->warn('No configured suppliers. Add credentials before syncing.');

            return self::SUCCESS;
        }

        $filters = array_filter(['brand' => $this->option('brand')]);

        foreach ($connectors as $key => $connector) {
            if ($this->option('now')) {
                $this->info("Syncing {$key} inline...");
                SyncSupplierCatalogJob::dispatchSync($key, $filters);
                $this->info("  done — see sync logs for detail.");

                continue;
            }

            SyncSupplierCatalogJob::dispatch($key, $filters);
            $this->info("Queued catalog sync for {$key}.");
        }

        if (! $this->option('now')) {
            $this->newLine();
            $this->comment('Jobs are queued. They run only while a queue worker is active.');
        }

        return self::SUCCESS;
    }
}
