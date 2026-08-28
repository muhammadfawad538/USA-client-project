<?php

namespace App\Console\Commands;

use App\Services\AdminAlertService;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Console\Command;
use Throwable;

/**
 * Watches supplier wallet balances — plan section 12: "Any wallet balance falling
 * below a configurable minimum threshold".
 *
 * A wallet hitting zero stops fulfilment for every order routed to that supplier,
 * so this is meant to run on a schedule and warn well before that point.
 */
class CheckSupplierBalances extends Command
{
    protected $signature = 'suppliers:check-balances
                            {--supplier= : Check only this supplier}';

    protected $description = 'Check supplier wallet balances and raise an alert for any below its configured minimum';

    public function handle(SupplierRegistry $registry, AdminAlertService $alerts): int
    {
        $connectors = $registry->configured();

        if ($only = $this->option('supplier')) {
            $connectors = array_filter($connectors, fn (SupplierConnector $c) => $c->key() === $only);
        }

        if (empty($connectors)) {
            $this->warn('No configured suppliers to check.');

            return self::SUCCESS;
        }

        $problems = 0;

        foreach ($connectors as $connector) {
            $problems += $this->checkSupplier($connector, $alerts);
        }

        $this->newLine();
        $this->line($problems === 0
            ? 'All checked balances are above their thresholds.'
            : sprintf('%d balance(s) below threshold. Alerts raised.', $problems));

        return self::SUCCESS;
    }

    private function checkSupplier(SupplierConnector $connector, AdminAlertService $alerts): int
    {
        $key = $connector->key();

        try {
            $balances = $connector->checkBalance();
        } catch (Throwable $e) {
            // Being unable to read the balance is itself worth knowing about — it
            // usually means the supplier is unreachable.
            $this->error(sprintf('%s: could not read balance — %s', $key, $e->getMessage()));
            $alerts->supplierOutage($key, 'Balance check failed: '.$e->getMessage());

            return 1;
        }

        /*
         * Record what was read, so the dashboard can show every supplier's wallet
         * without querying five APIs on page load. Written before the threshold
         * checks below: the figures are worth keeping even when one is alarming.
         */
        foreach ($balances as $balance) {
            \App\Models\SupplierBalanceRecord::updateOrCreate(
                ['supplier_key' => $key, 'currency' => strtoupper($balance->currency)],
                [
                    'amount'     => $balance->amount,
                    'is_sandbox' => $balance->sandbox ?? false,
                    'checked_at' => now(),
                ]
            );
        }

        if (empty($balances)) {
            $this->warn(sprintf('%s: no balances reported.', $key));

            return 0;
        }

        $threshold = (float) config('services.'.$key.'.balance_threshold', config('services.default_balance_threshold', 50));
        $problems  = 0;

        foreach ($balances as $balance) {
            $label = sprintf('%s %s %s', $key, number_format($balance->amount, 2), $balance->currency);

            if ($balance->amount < $threshold) {
                $this->error($label.'  BELOW THRESHOLD ('.number_format($threshold, 2).')');
                $alerts->walletLow($key, $balance->amount, $balance->currency, $threshold);
                $problems++;

                continue;
            }

            $this->info($label.'  ok');

            // Topped back up, so clear any standing warning rather than leaving an
            // operator to dismiss something that has already been dealt with.
            $alerts->walletRestored($key, $balance->currency);
        }

        return $problems;
    }
}
