<?php

namespace Tests\Feature;

use App\Models\SyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Keeping the sync log readable.
 *
 * The client's point on 24 Aug: syncing never stops, so this table only grows, and
 * one nobody can page through is one nobody reads.
 *
 * The rule that matters is the asymmetry. A successful sync from a month ago tells
 * you nothing the catalogue does not already show. A failure from a month ago is
 * exactly what you go looking for when a product turns out to be missing.
 */
class SyncLogPruningTest extends TestCase
{
    use RefreshDatabase;

    private function log(string $status, int $daysAgo): SyncLog
    {
        $log = SyncLog::create([
            'provider' => 'keybin',
            'type'     => 'catalog_sync',
            'entity'   => 'Product',
            'status'   => $status,
            'message'  => 'test entry',
        ]);

        // Written straight to the column: created_at is set by the model on insert.
        $log->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();

        return $log;
    }

    public function test_old_successes_are_removed(): void
    {
        $this->log('success', 30);

        $this->artisan('sync-logs:prune')->assertExitCode(0);

        $this->assertSame(0, SyncLog::count());
    }

    public function test_recent_successes_are_kept(): void
    {
        $this->log('success', 3);

        $this->artisan('sync-logs:prune');

        $this->assertSame(1, SyncLog::count());
    }

    /** The asymmetry, which is the whole point of the retention rule. */
    public function test_a_failure_outlives_a_success_of_the_same_age(): void
    {
        $this->log('success', 30);
        $this->log('failed', 30);

        $this->artisan('sync-logs:prune');

        $this->assertSame(1, SyncLog::count());
        $this->assertSame('failed', SyncLog::first()->status);
    }

    public function test_failures_go_eventually_too(): void
    {
        $this->log('failed', 200);

        $this->artisan('sync-logs:prune');

        $this->assertSame(0, SyncLog::count());
    }

    /** Retention is tunable, since how much history is useful is an operations call. */
    public function test_the_window_can_be_changed(): void
    {
        $this->log('success', 10);

        $this->artisan('sync-logs:prune', ['--days' => 5]);

        $this->assertSame(0, SyncLog::count());
    }

    /**
     * A failure window shorter than the success one would quietly delete failures
     * first, which is backwards. It is clamped rather than obeyed.
     */
    public function test_failures_are_never_pruned_sooner_than_successes(): void
    {
        $this->log('failed', 20);

        $this->artisan('sync-logs:prune', ['--days' => 30, '--failure-days' => 1]);

        $this->assertSame(1, SyncLog::count(), 'A failure must not be dropped before a success of the same age');
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $this->log('success', 30);

        $this->artisan('sync-logs:prune', ['--dry-run' => true]);

        $this->assertSame(1, SyncLog::count());
    }
}
