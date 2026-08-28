<?php

namespace App\Console\Commands;

use App\Jobs\SyncSupplierCatalogJob;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Walk every connected supplier's catalogue from the beginning, one at a time.
 *
 * The scheduled syncs each run on their own cron and nothing stopped four of them
 * being in flight together, which meant four sets of rate limits being pushed at
 * once. This starts the first supplier and puts the rest in a queue; each walk
 * starts the next one as it finishes.
 *
 * Slow on purpose. A full re-import is not urgent and a supplier that refuses us is
 * far more expensive than one that takes an extra hour, so `--rate` caps how many
 * requests a minute any connector may make while the sweep runs.
 */
class ResyncAllSuppliersCommand extends Command
{
    protected $signature = 'suppliers:resync-all
        {--rate=10 : Requests per minute ceiling applied to every supplier}
        {--only=* : Limit the sweep to these suppliers}
        {--status : Show what is walking and what is waiting, and change nothing}
        {--watch : Redraw the status every few seconds until stopped}';

    protected $description = 'Re-import every supplier catalogue in turn, gently';

    public function handle(SupplierRegistry $registry): int
    {
        if ($this->option('watch')) {
            return $this->watch();
        }

        if ($this->option('status')) {
            return $this->showStatus();
        }

        $only = array_filter((array) $this->option('only'));

        $suppliers = collect($registry->configured())
            ->map(fn ($connector) => $connector->key())
            ->when($only !== [], fn ($all) => $all->filter(fn ($key) => in_array($key, $only, true)))
            ->values()
            ->all();

        if ($suppliers === []) {
            $this->error('No configured suppliers to sync.');

            return self::FAILURE;
        }

        $rate = max(1, (int) $this->option('rate'));

        /*
         * Held rather than passed through the jobs. The ceiling has to apply to every
         * connector for as long as the sweep runs, including the continuations that
         * each walk dispatches for itself, and those are separate jobs with their own
         * filters.
         */
        Cache::put('sync:rate_limit', $rate, now()->addHours(12));

        // A sweep that starts while something is mid-walk would be queued behind it
        // and look like nothing happened, so say so rather than appear to hang.
        if ($walking = Cache::get('sync:walking')) {
            $this->warn($walking.' is already walking. The sweep will begin once it finishes.');
        }

        [$first, $rest] = [array_shift($suppliers), $suppliers];

        Cache::put('sync:pending', $rest, now()->addHours(12));

        SyncSupplierCatalogJob::dispatch($first);

        $this->info('Re-import queued, one supplier at a time, at '.$rate.' requests a minute.');
        $this->newLine();
        $this->line('  first   '.$first);

        foreach ($rest as $key) {
            $this->line('  then    '.$key);
        }

        $this->newLine();
        $this->comment('Follow it with: php artisan suppliers:resync-all --status');

        return self::SUCCESS;
    }

    /**
     * The same status, redrawn.
     *
     * The question this answers is "is it doing anything at all", and the honest way
     * to answer it is to show the counts moving rather than a spinner that would
     * keep spinning over a hung run.
     */
    private function watch(): int
    {
        while (true) {
            $this->output->write("\033[2J\033[H");
            $this->line('  '.now()->toDateTimeString().'   (ctrl-c to stop watching, the sweep keeps running)');
            $this->newLine();
            $this->showStatus();
            sleep(5);
        }

        return self::SUCCESS;
    }

    private function showStatus(): int
    {
        $walking = Cache::get('sync:walking');
        $pending = Cache::get('sync:pending', []);
        $rate    = Cache::get('sync:rate_limit');

        $this->line('  walking now : '.($walking ?: 'nothing'));
        $this->line('  waiting     : '.($pending ? implode(', ', $pending) : 'nobody'));
        $this->line('  rate ceiling: '.($rate ? $rate.' requests a minute' : 'each supplier\'s own default'));

        $this->newLine();

        $rows = \App\Models\SupplierProductOffer::query()
            ->selectRaw('supplier_key, count(*) as offers, sum(stock_available) as in_stock, max(last_synced_at) as seen')
            ->groupBy('supplier_key')
            ->orderBy('supplier_key')
            ->get()
            ->map(function ($r) use ($walking) {
                $p = Cache::get('sync:progress:'.$r->supplier_key, []);

                // Silence is the thing worth seeing. A walk whose heartbeat stopped
                // reads as stalled rather than simply quiet.
                $beat = isset($p['at']) ? \Illuminate\Support\Carbon::parse($p['at']) : null;
                $ago  = $beat ? (int) round($beat->diffInSeconds(now())) : null;

                return [
                    ($r->supplier_key === $walking ? '> ' : '  ').$r->supplier_key,
                    number_format($r->offers),
                    number_format((int) $r->in_stock),
                    isset($p['imported']) ? number_format($p['imported']) : '-',
                    $p['page'] ?? '-',
                    $ago === null ? '-' : ($ago < 90 ? $ago.'s ago' : ($r->supplier_key === $walking ? 'STALLED '.$ago.'s' : $ago.'s ago')),
                ];
            })
            ->all();

        $this->table(
            ['supplier', 'offers held', 'in stock', 'this run', 'page', 'last heartbeat'],
            $rows
        );

        return self::SUCCESS;
    }
}
