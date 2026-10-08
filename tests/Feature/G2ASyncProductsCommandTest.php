<?php

namespace Tests\Feature;

use App\Jobs\ProcessG2AProductsSync;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The dispatcher for ProcessG2AProductsSync.
 *
 * Deliberately much simpler than G2GSyncProductsCommandTest's own command: G2A
 * takes no brand/category scoping at all, so there is nothing to fan out here
 * -- one dispatch per invocation, full stop.
 */
class G2ASyncProductsCommandTest extends TestCase
{
    public function test_it_dispatches_one_process_g2a_products_sync_job(): void
    {
        Queue::fake();

        $this->artisan('g2a:sync-products')->assertSuccessful();

        Queue::assertPushed(ProcessG2AProductsSync::class, 1);
    }

    public function test_updated_after_and_before_options_are_passed_through(): void
    {
        Queue::fake();

        $this->artisan('g2a:sync-products', [
            '--updated-after'  => '2026-01-01T00:00:00Z',
            '--updated-before' => '2026-02-01T00:00:00Z',
        ])->assertSuccessful();

        Queue::assertPushed(ProcessG2AProductsSync::class, function ($job) {
            $ref = new \ReflectionClass($job);

            $from = $ref->getProperty('updatedAtFrom');
            $to   = $ref->getProperty('updatedAtTo');
            $from->setAccessible(true);
            $to->setAccessible(true);

            return $from->getValue($job) === '2026-01-01T00:00:00Z'
                && $to->getValue($job) === '2026-02-01T00:00:00Z';
        });
    }

    public function test_omitted_options_leave_both_null(): void
    {
        Queue::fake();

        $this->artisan('g2a:sync-products')->assertSuccessful();

        Queue::assertPushed(ProcessG2AProductsSync::class, function ($job) {
            $ref  = new \ReflectionClass($job);
            $from = $ref->getProperty('updatedAtFrom');
            $to   = $ref->getProperty('updatedAtTo');
            $from->setAccessible(true);
            $to->setAccessible(true);

            return $from->getValue($job) === null && $to->getValue($job) === null;
        });
    }
}
