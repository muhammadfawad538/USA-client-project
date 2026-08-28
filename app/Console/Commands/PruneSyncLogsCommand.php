<?php

namespace App\Console\Commands;

use App\Models\SyncLog;
use Illuminate\Console\Command;

/**
 * Keep the sync log from growing without limit.
 *
 * The client raised this on 24 Aug: syncing runs continuously, so the log only ever
 * gets bigger, and a table nobody can page through is a table nobody reads.
 *
 * Failures are kept far longer than successes, and deliberately. A successful sync
 * from three weeks ago tells you nothing you cannot see in the catalogue itself; a
 * failure from three weeks ago is the thing you go looking for when a product turns
 * out to be missing or a supplier quietly stopped answering.
 *
 * Deleted in chunks rather than one statement. A single DELETE across hundreds of
 * thousands of rows holds locks long enough to stall the syncs writing to the same
 * table, which is the opposite of housekeeping.
 */
class PruneSyncLogsCommand extends Command
{
    protected $signature = 'sync-logs:prune
                            {--days=14 : Keep successful entries for this many days}
                            {--failure-days=90 : Keep failures for this many days}
                            {--dry-run : Report what would go without deleting}';

    protected $description = 'Delete old sync log entries, keeping failures for longer';

    /** Rows per delete, so the syncs writing to this table are not blocked. */
    private const CHUNK = 1000;

    public function handle(): int
    {
        $dryRun       = (bool) $this->option('dry-run');
        $successDays  = max(1, (int) $this->option('days'));
        $failureDays  = max($successDays, (int) $this->option('failure-days'));

        $successCutoff = now()->subDays($successDays);
        $failureCutoff = now()->subDays($failureDays);

        $stale = fn () => SyncLog::query()->where(function ($q) use ($successCutoff, $failureCutoff) {
            $q->where(function ($inner) use ($successCutoff) {
                $inner->where('status', '!=', 'failed')->where('created_at', '<', $successCutoff);
            })->orWhere(function ($inner) use ($failureCutoff) {
                $inner->where('status', 'failed')->where('created_at', '<', $failureCutoff);
            });
        });

        $total = $stale()->count();

        if ($total === 0) {
            $this->info('Nothing to prune. '.SyncLog::count().' entries, all within the retention window.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info(sprintf(
                'Would delete %d of %d entries: successes older than %d days, failures older than %d.',
                $total,
                SyncLog::count(),
                $successDays,
                $failureDays
            ));

            return self::SUCCESS;
        }

        $deleted = 0;

        do {
            $removed = $stale()->limit(self::CHUNK)->delete();
            $deleted += $removed;
        } while ($removed > 0);

        $this->info(sprintf(
            'Pruned %d entries. %d remain: successes from the last %d days, failures from the last %d.',
            $deleted,
            SyncLog::count(),
            $successDays,
            $failureDays
        ));

        return self::SUCCESS;
    }
}
