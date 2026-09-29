<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Locks in the daily G2G catalogue sync schedule, so a future change to
 * routes/console.php shows up as a visible test failure rather than silently
 * dropping or re-timing one of the three jobs.
 *
 * Brands (02:00) -> category discovery (03:00) -> brand-based sync scoped to
 * our own catalogue via --only-mapped (04:00), each an hour clear of the one
 * before it. --only-mapped exists specifically so this doesn't also dispatch
 * one job per every G2G brand regardless of whether DigVault sells it -- that
 * would be the bare command, which must never be what's scheduled here.
 */
class G2GCatalogueScheduleTest extends TestCase
{
    /** @return array<int, \Illuminate\Console\Scheduling\Event> */
    private function g2gEvents(): array
    {
        $schedule = app(Schedule::class);

        return array_values(array_filter(
            $schedule->events(),
            fn ($event) => str_contains($event->command, 'g2g:')
        ));
    }

    private function findEvent(array $events, string $commandFragment)
    {
        foreach ($events as $event) {
            if (str_contains($event->command, $commandFragment)) {
                return $event;
            }
        }

        return null;
    }

    public function test_brand_sync_still_runs_daily_at_0200(): void
    {
        $event = $this->findEvent($this->g2gEvents(), 'g2g:sync-brands');

        $this->assertNotNull($event, 'g2g:sync-brands must still be scheduled.');
        $this->assertSame('0 2 * * *', $event->expression);
    }

    public function test_category_discovery_still_runs_daily_at_0300(): void
    {
        $events = $this->g2gEvents();
        $event  = $this->findEvent($events, '--discover-by-category');

        $this->assertNotNull($event, 'g2g:sync-products --discover-by-category must still be scheduled.');
        $this->assertSame('0 3 * * *', $event->expression);
    }

    public function test_only_mapped_brand_sync_is_scheduled_daily_at_0400(): void
    {
        $event = $this->findEvent($this->g2gEvents(), '--only-mapped');

        $this->assertNotNull($event, 'g2g:sync-products --only-mapped must be scheduled.');
        $this->assertStringContainsString('g2g:sync-products', $event->command);
        $this->assertSame('0 4 * * *', $event->expression);
    }

    /** The bare, unscoped command must never be what actually gets scheduled. */
    public function test_the_full_bare_command_is_not_scheduled(): void
    {
        $events = $this->g2gEvents();

        $bareProductsSync = array_filter($events, function ($event) {
            return str_contains($event->command, 'g2g:sync-products')
                && ! str_contains($event->command, '--discover-by-category')
                && ! str_contains($event->command, '--only-mapped');
        });

        $this->assertSame(
            [],
            array_values($bareProductsSync),
            'g2g:sync-products must never be scheduled without --discover-by-category or --only-mapped.'
        );
    }

    public function test_only_mapped_run_logs_its_output(): void
    {
        $event = $this->findEvent($this->g2gEvents(), '--only-mapped');

        $this->assertNotNull($event);
        $this->assertStringContainsString(
            storage_path('logs/g2g-sync-products-mapped.log'),
            (string) $event->output,
            'The --only-mapped run should append its output to a log file so dispatch counts/warnings are retained.'
        );
    }

    /** Exactly three G2G jobs on the schedule -- no fourth one slipped in. */
    public function test_exactly_three_g2g_jobs_are_scheduled(): void
    {
        $this->assertCount(3, $this->g2gEvents());
    }
}
