<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Locks in the daily G2A catalogue sync schedule, the same way
 * G2GCatalogueScheduleTest locks in G2G's -- so a future change to
 * routes/console.php shows up as a visible test failure rather than silently
 * dropping or re-timing it.
 *
 * g2a:sync-products (04:30) keeps g2a_products current, an hour clear of the
 * G2G brand-sync block above it. The existing listings:refresh schedule
 * (every 4 hours, unscoped) already carries the resulting drift out to G2A --
 * RefreshMarketplaceListings' own marketplace branch is already generic, so
 * nothing new had to be added there or to its own schedule entry.
 */
class G2ACatalogueScheduleTest extends TestCase
{
    /** @return array<int, \Illuminate\Console\Scheduling\Event> */
    private function events(): array
    {
        $schedule = app(Schedule::class);

        return array_values(array_filter(
            $schedule->events(),
            fn ($event) => str_contains($event->command, 'g2a:sync-products')
        ));
    }

    public function test_g2a_catalogue_sync_runs_daily_at_0430(): void
    {
        $events = $this->events();

        $this->assertCount(1, $events, 'g2a:sync-products must be scheduled exactly once.');
        $this->assertSame('30 4 * * *', $events[0]->expression);
    }

    /** The existing, unscoped listings:refresh schedule must be left exactly as it was. */
    public function test_the_existing_listings_refresh_schedule_is_unchanged(): void
    {
        $schedule = app(Schedule::class);

        $events = array_values(array_filter(
            $schedule->events(),
            fn ($event) => str_contains($event->command, 'listings:refresh')
        ));

        $this->assertCount(1, $events, 'listings:refresh must still be scheduled exactly once, unscoped.');
        $this->assertStringNotContainsString('--marketplace', $events[0]->command);
        $this->assertSame('45 */4 * * *', $events[0]->expression);
    }
}
