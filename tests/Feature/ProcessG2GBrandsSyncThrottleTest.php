<?php

namespace Tests\Feature;

use App\Jobs\ProcessG2GBrandsSync;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Being throttled by our own per-minute G2G budget is back-pressure, not a
 * broken sync -- but ProcessG2GBrandsSync used to treat it exactly like any
 * other API error: caught by a generic `catch (Exception)`, released with a
 * fixed 10-second backoff, and burning one of only 3 tries. Every brand-sync
 * job dispatched by g2g:sync-brands lands on the queue together with no
 * spacing, all drawing on the same shared background budget (ApiThrottle), so
 * a service's *second* page request can be throttled purely by that
 * congestion -- not by anything G2G itself refused -- and 3 quick attempts is
 * not enough to wait that out. These tests cover the fix: ApiRateLimitException
 * now gets its own branch, released using the exception's own retry-after
 * value, with retryUntil() giving it two hours to survive repeated throttling
 * -- mirroring ProcessG2GProductsSync's own fix for the identical problem.
 */
class ProcessG2GBrandsSyncThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function job(): ProcessG2GBrandsSync
    {
        return (new ProcessG2GBrandsSync('svc-1', 'Test Service'))->withFakeQueueInteractions();
    }

    public function test_a_throttle_exception_releases_the_job_with_g2gs_own_retry_after_delay(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('brands')
                ->once()
                ->with('svc-1', null)
                ->andThrow(new ApiRateLimitException('g2g', 42));
        });

        $job = $this->job();
        $job->handle($g2g);

        $job->assertReleased(42);
    }

    public function test_a_throttle_does_not_get_treated_as_a_permanent_failure(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('brands')
                ->once()
                ->andThrow(new ApiRateLimitException('g2g', 5));
        });

        $job = $this->job();
        $job->handle($g2g);

        // release() is the "come back later" path; fail() is the "give up for
        // good" path. A throttle must only ever take the first one -- and the
        // job must never have deleted itself either, since nothing succeeded.
        $job->assertReleased();
        $job->assertNotFailed();
        $job->assertNotDeleted();
    }

    public function test_retry_until_gives_the_job_two_hours_to_survive_throttling(): void
    {
        $job = new ProcessG2GBrandsSync('svc-1', 'Test Service');

        $this->assertEqualsWithDelta(
            now()->addHours(2)->getTimestamp(),
            $job->retryUntil()->getTimestamp(),
            5,
            'retryUntil() should give the job roughly two hours to wait out throttling.'
        );
    }

    /** A genuine API/network error must still be handled exactly as before. */
    public function test_a_generic_exception_still_uses_the_fixed_backoff(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('brands')
                ->once()
                ->andThrow(new \Exception('Connection reset by peer'));
        });

        $job = $this->job();
        $job->handle($g2g);

        $job->assertReleased(10); // the job's own $backoff, unchanged
        $job->assertNotFailed();
    }

    /** The two branches must not be confused with each other going forward. */
    public function test_a_generic_exception_is_not_treated_as_a_throttle(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('brands')
                ->once()
                ->andThrow(new \Exception('Some other failure'));
        });

        $job = $this->job();
        $job->handle($g2g);

        // A generic failure must never be released with a throttle-style delay
        // that has nothing to do with the fixed $backoff.
        $this->assertNotSame(42, $job->job->releaseDelay);
        $job->assertReleased(10);
    }
}
