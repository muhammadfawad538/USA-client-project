<?php

namespace App\Console\Commands;

use App\Services\Storefront\StoreCreditLedger;
use Illuminate\Console\Command;

/**
 * Retire subscription store credit that has run out of time.
 *
 * Same reasoning as loyalty:expire: without this, a balance would keep counting
 * credit nobody can spend, and a customer would go to check out expecting money
 * that is not there.
 */
class ExpireStoreCredits extends Command
{
    protected $signature = 'store-credit:expire';

    protected $description = 'Expire subscription store credit three months after it was granted';

    public function handle(StoreCreditLedger $ledger): int
    {
        $expired = $ledger->expire();

        $this->info($expired == 0.0
            ? 'No store credit was due to expire.'
            : number_format($expired, 2).' in store credit expired.');

        return self::SUCCESS;
    }
}
