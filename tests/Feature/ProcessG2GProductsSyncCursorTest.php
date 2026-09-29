<?php

namespace Tests\Feature;

use App\Jobs\ProcessG2GProductsSync;
use App\Models\G2GProduct;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The whole multi-page do-while in ProcessG2GProductsSync used to sit inside
 * one try/catch, so a throttle on page 3 discarded pages 1 and 2's own cursor
 * along with it -- the next attempt walked the category/brand from page 1
 * again. For a category as large as this catalogue's own "Accounts" service
 * (roughly a thousand brands' worth of listings behind one real category),
 * repeated restarts near the same early page can mean a walk that never
 * actually finishes, even though the job itself never fails outright.
 *
 * These tests prove the fix: a throttled release persists the last
 * successfully fetched page's cursor for this exact service/brand/category
 * walk, and a resumed attempt asks G2G for the next page, not page 1.
 */
class ProcessG2GProductsSyncCursorTest extends TestCase
{
    use RefreshDatabase;

    private function cacheKey(string $serviceId, string $brandId, string $categoryId = ''): string
    {
        return "g2g-products-cursor:{$serviceId}|{$brandId}|{$categoryId}";
    }

    public function test_a_throttled_page_persists_the_cursor_for_this_exact_walk(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', null, false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [['product_id' => 'p-1', 'product_name' => 'Product 1']],
                        'after' => 'cursor-2',
                    ],
                ]);

            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', null, false, 'cursor-2')
                ->andThrow(new ApiRateLimitException('g2g', 9));
        });

        $job = (new ProcessG2GProductsSync('svc-1', 'brand-1', 'Brand One'))->withFakeQueueInteractions();
        $job->handle($g2g);

        $job->assertReleased(9);

        $this->assertSame('cursor-2', Cache::get($this->cacheKey('svc-1', 'brand-1')));
        // Page 1's own product is written immediately, not held back until the
        // whole walk finishes.
        $this->assertSame(1, G2GProduct::where('product_id', 'p-1')->count());
    }

    public function test_a_resumed_attempt_asks_for_the_next_page_not_page_one(): void
    {
        Cache::put($this->cacheKey('svc-1', 'brand-1'), 'cursor-2', now()->addHour());

        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', null, false, 'cursor-2') // never null -- proves it did not restart
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [['product_id' => 'p-2', 'product_name' => 'Product 2']],
                        'after' => null,
                    ],
                ]);
        });

        $job = new ProcessG2GProductsSync('svc-1', 'brand-1', 'Brand One');
        $job->handle($g2g);

        $this->assertSame(1, G2GProduct::where('product_id', 'p-2')->count());
        $this->assertNull(Cache::get($this->cacheKey('svc-1', 'brand-1')), 'A completed walk must clear its own progress.');
    }

    /** A category-only discovery walk (no brand) resumes correctly too. */
    public function test_a_resumed_category_only_walk_asks_for_the_next_page(): void
    {
        Cache::put($this->cacheKey('svc-1', '', 'cat-1'), 'cursor-2', now()->addHour());

        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-1', false, 'cursor-2')
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [['product_id' => 'p-cat-2', 'brand_id' => 'brand-x', 'brand_name' => 'Brand X']],
                        'after' => null,
                    ],
                ]);
        });

        $job = new ProcessG2GProductsSync('svc-1', '', 'Category Discovery', 'cat-1');
        $job->handle($g2g);

        $this->assertSame(1, G2GProduct::where('product_id', 'p-cat-2')->count());
        $this->assertNull(Cache::get($this->cacheKey('svc-1', '', 'cat-1')), 'A completed walk must clear its own progress.');
    }

    public function test_a_fully_completed_walk_clears_its_own_saved_progress(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', null, false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [['product_id' => 'p-1', 'product_name' => 'Product 1']],
                        'after' => null,
                    ],
                ]);
        });

        $job = new ProcessG2GProductsSync('svc-1', 'brand-1', 'Brand One');
        $job->handle($g2g);

        $this->assertNull(Cache::get($this->cacheKey('svc-1', 'brand-1')));
    }

    /** A generic (non-throttle) failure must still behave exactly as before. */
    public function test_a_generic_exception_still_leaves_the_saved_progress_intact(): void
    {
        $g2g = $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', null, false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [['product_id' => 'p-1', 'product_name' => 'Product 1']],
                        'after' => 'cursor-2',
                    ],
                ]);

            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', null, false, 'cursor-2')
                ->andThrow(new \Exception('Some other failure'));
        });

        $job = new ProcessG2GProductsSync('svc-1', 'brand-1', 'Brand One');

        // The generic catch logs and returns without releasing or failing --
        // exactly as before this fix.
        $job->handle($g2g);

        $this->assertSame('cursor-2', Cache::get($this->cacheKey('svc-1', 'brand-1')));
    }
}
