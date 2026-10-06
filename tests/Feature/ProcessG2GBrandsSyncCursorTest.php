<?php

namespace Tests\Feature;

use App\Jobs\ProcessG2GBrandsSync;
use App\Models\G2GBrand;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Before this fix, the whole per-page try/catch in ProcessG2GBrandsSync had
 * nothing surviving past its own iteration: a throttle on page 2 discarded
 * page 1's cursor along with everything else, and the next attempt walked
 * from page 1 again -- repeating work at best, and at worst (once the walk
 * did eventually finish) wrongly retiring page 1's own already-correct brands
 * because the final attempt's own $activeBrandIds never saw them again.
 *
 * These tests prove the fix: a throttled release persists the cursor plus
 * everything seen so far, a resumed attempt asks G2G for the *next* page (not
 * page 1), and the eventual retire step sees the whole walk, not just the
 * last attempt's slice of it.
 */
class ProcessG2GBrandsSyncCursorTest extends TestCase
{
    use RefreshDatabase;

    private function job(): ProcessG2GBrandsSync
    {
        return (new ProcessG2GBrandsSync('svc-1', 'Test Service'))->withFakeQueueInteractions();
    }

    public function test_a_throttled_page_persists_the_cursor_and_brands_seen_so_far(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('brands')
                ->once()
                ->with('svc-1', null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'brand_list' => [
                            ['brand_id' => 'brand-1', 'brand_name' => 'Brand One'],
                            ['brand_id' => 'brand-2', 'brand_name' => 'Brand Two'],
                        ],
                        'after' => 'cursor-2',
                    ],
                ]);

            $mock->shouldReceive('brands')
                ->once()
                ->with('svc-1', 'cursor-2')
                ->andThrow(new ApiRateLimitException('g2g', 7));
        });

        $job = $this->job();
        $job->handle($g2g);

        $job->assertReleased(7);

        $progress = Cache::get('g2g-brands-progress:svc-1');

        $this->assertNotNull($progress, 'Progress must be saved before the throttle is hit.');
        $this->assertSame('cursor-2', $progress['after']);
        $this->assertSame(2, $progress['total_synced']);
        $this->assertEqualsCanonicalizing(['brand-1', 'brand-2'], $progress['active_brand_ids']);

        // Page 1's brands are written immediately, not held back until the
        // whole walk finishes.
        $this->assertSame(2, G2GBrand::where('service_id', 'svc-1')->count());
    }

    public function test_a_resumed_attempt_asks_for_the_next_page_not_page_one(): void
    {
        // Page 1's brands were already written to the database by the earlier
        // (throttled) attempt -- only the cache progress and this row-writing
        // are what a resume actually depends on separately.
        G2GBrand::insert([
            ['service_id' => 'svc-1', 'brand_id' => 'brand-1', 'brand_name' => 'Brand One', 'created_at' => now(), 'updated_at' => now()],
            ['service_id' => 'svc-1', 'brand_id' => 'brand-2', 'brand_name' => 'Brand Two', 'created_at' => now(), 'updated_at' => now()],
        ]);

        Cache::put('g2g-brands-progress:svc-1', [
            'after'            => 'cursor-2',
            'total_synced'     => 2,
            'active_brand_ids' => ['brand-1', 'brand-2'],
        ], now()->addHour());

        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('brands')
                ->once()
                ->with('svc-1', 'cursor-2') // never null -- proves it did not restart
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'brand_list' => [
                            ['brand_id' => 'brand-3', 'brand_name' => 'Brand Three'],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        $this->job()->handle($g2g);

        $this->assertSame(3, G2GBrand::where('service_id', 'svc-1')->count());
        $this->assertNull(Cache::get('g2g-brands-progress:svc-1'), 'A completed walk must clear its own progress.');
    }

    /**
     * The regression this whole fix exists to prevent: retiring page 1's own
     * brands because a resumed final attempt never saw them again itself.
     */
    public function test_resumed_completion_does_not_wrongly_retire_brands_from_before_the_throttle(): void
    {
        G2GBrand::create(['service_id' => 'svc-1', 'brand_id' => 'brand-old', 'brand_name' => 'No longer offered']);

        Cache::put('g2g-brands-progress:svc-1', [
            'after'            => 'cursor-2',
            'total_synced'     => 2,
            'active_brand_ids' => ['brand-1', 'brand-2'],
        ], now()->addHour());

        // brand-1/brand-2 are written by an earlier attempt for this test's
        // purposes -- what matters here is only what the resumed attempt does.
        G2GBrand::insert([
            ['service_id' => 'svc-1', 'brand_id' => 'brand-1', 'brand_name' => 'Brand One', 'created_at' => now(), 'updated_at' => now()],
            ['service_id' => 'svc-1', 'brand_id' => 'brand-2', 'brand_name' => 'Brand Two', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('brands')
                ->once()
                ->with('svc-1', 'cursor-2')
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'brand_list' => [
                            ['brand_id' => 'brand-3', 'brand_name' => 'Brand Three'],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        $this->job()->handle($g2g);

        $remaining = G2GBrand::where('service_id', 'svc-1')->pluck('brand_id')->all();

        $this->assertEqualsCanonicalizing(['brand-1', 'brand-2', 'brand-3'], $remaining);
        $this->assertNotContains('brand-old', $remaining, 'brand-old is genuinely gone from G2G and should still be retired.');
    }

    /** A generic (non-throttle) failure must still behave exactly as before. */
    public function test_a_generic_exception_still_releases_with_the_fixed_backoff_and_still_saves_progress(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('brands')
                ->once()
                ->with('svc-1', null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'brand_list' => [['brand_id' => 'brand-1', 'brand_name' => 'Brand One']],
                        'after' => 'cursor-2',
                    ],
                ]);

            $mock->shouldReceive('brands')
                ->once()
                ->with('svc-1', 'cursor-2')
                ->andThrow(new \Exception('Connection reset by peer'));
        });

        $job = $this->job();
        $job->handle($g2g);

        $job->assertReleased(10); // the job's own $backoff, unchanged
        $this->assertSame('cursor-2', Cache::get('g2g-brands-progress:svc-1')['after']);
    }
}
