<?php

namespace App\Console\Commands;

use App\Jobs\ProcessG2AProductsSync;
use Illuminate\Console\Command;

/**
 * Dispatch the G2A catalogue sync job (ProcessG2AProductsSync).
 *
 * The G2A equivalent of G2GSyncProducts, but deliberately much simpler: G2A's
 * own GET /v1/products takes no brand/category scoping at all (confirmed --
 * see ProcessG2AProductsSync's own docblock), so there is nothing here to fan
 * out per brand the way G2G needs. One dispatch walks the whole catalogue via
 * the job's own page cursor.
 *
 * This is what keeps g2a_products current -- the table G2AProductMatcher (and
 * therefore SyncProductToG2AJob's automatic matching) reads. Without this
 * scheduled, the local cache never updates and every product falls through to
 * Manual Review for lack of any candidate to match against.
 */
class G2ASyncProducts extends Command
{
    protected $signature = 'g2a:sync-products
                            {--updated-after= : Only pass G2A updatedAtFrom -- narrows an incremental walk}
                            {--updated-before= : Only pass G2A updatedAtTo -- narrows an incremental walk}';

    protected $description = 'Dispatch the G2A catalogue sync job (keeps g2a_products current)';

    public function handle(): int
    {
        ProcessG2AProductsSync::dispatch(
            $this->option('updated-after') ?: null,
            $this->option('updated-before') ?: null
        );

        $this->info('Dispatched the G2A catalogue sync job.');

        return self::SUCCESS;
    }
}
