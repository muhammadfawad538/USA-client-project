<?php

namespace App\Console\Commands;

use App\Jobs\ImportRelogradeProductsJob;
use Illuminate\Console\Command;

/**
 * Import the Relograde catalog.
 *
 * This command used to carry its own copy of the import logic, duplicating
 * ImportRelogradeProductsJob. The two drifted: the command's field mapping was
 * missing price_amount, price_incl_vat, face_value_amount, face_value_currency and
 * is_stocked, so every product it imported had no price and read as out of stock —
 * which meant nothing could be priced or listed.
 *
 * There is now one implementation. The command dispatches the job.
 */
class ImportRelogradeProducts extends Command
{
    protected $signature = 'relograde:import-products
                            {--now : Run inline instead of queueing}';

    protected $description = 'Import all products from Relograde';

    public function handle(): int
    {
        if ($this->option('now')) {
            $this->info('Importing Relograde products inline...');
            ImportRelogradeProductsJob::dispatchSync();
            $this->info('Done. See Sync Logs for the result.');

            return self::SUCCESS;
        }

        ImportRelogradeProductsJob::dispatch();

        $this->info('Queued the Relograde product import.');
        $this->comment('It runs only while a queue worker is active. Use --now to run inline.');

        return self::SUCCESS;
    }
}
