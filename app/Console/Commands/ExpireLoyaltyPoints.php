<?php

namespace App\Console\Commands;

use App\Services\Storefront\LoyaltyLedger;
use Illuminate\Console\Command;

/**
 * Retire DV Gold that has run out of time.
 *
 * The client's policy is a configured number of months from earning (see
 * config/loyalty.php's expires_after_months). Without this the balance on screen
 * would keep counting points nobody can spend, which is worse than the points simply
 * being gone: a customer would go to check out expecting a discount that is not there.
 */
class ExpireLoyaltyPoints extends Command
{
    protected $signature = 'loyalty:expire';

    protected $description = 'Expire DV Gold points that have reached their configured expiry date';

    public function handle(LoyaltyLedger $ledger): int
    {
        $expired = $ledger->expire();

        $this->info($expired === 0
            ? 'No points were due to expire.'
            : number_format($expired).' point(s) expired.');

        return self::SUCCESS;
    }
}
