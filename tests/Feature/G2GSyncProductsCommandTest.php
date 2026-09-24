<?php

namespace Tests\Feature;

use App\Jobs\ProcessG2GProductsSync;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The dispatcher for ProcessG2GProductsSync -- brand-based (existing) and
 * category-based discovery (new, complementary, see ProcessG2GProductsSync's
 * own docblock for why: G2G's /v2/brands stops at 1,000 brands per service,
 * so a brand past that point is never reachable by the brand-based path no
 * matter how often it runs).
 */
class G2GSyncProductsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_discover_by_category_dispatches_one_job_per_real_category_with_no_brand(): void
    {
        Queue::fake();

        G2GCategory::create(['category_id' => 'cat-1', 'service_id' => 'svc-1', 'category_name' => 'Gift Cards']);
        G2GCategory::create(['category_id' => 'cat-2', 'service_id' => 'svc-2', 'category_name' => 'Top Up']);
        // A virtual (synthetic) category is never a real G2G category and must
        // never be dispatched -- same rule the resolver already enforces.
        G2GCategory::create(['category_id' => 'virtual_x', 'service_id' => 'svc-1', 'category_name' => 'Parent']);

        $this->artisan('g2g:sync-products', ['--discover-by-category' => true])
            ->assertSuccessful();

        Queue::assertPushed(ProcessG2GProductsSync::class, 2);

        Queue::assertPushed(ProcessG2GProductsSync::class, function ($job) {
            $ref = new \ReflectionClass($job);

            $serviceId  = $ref->getProperty('serviceId');
            $brandId    = $ref->getProperty('brandId');
            $categoryId = $ref->getProperty('categoryId');
            $serviceId->setAccessible(true);
            $brandId->setAccessible(true);
            $categoryId->setAccessible(true);

            return $serviceId->getValue($job) === 'svc-1'
                && $brandId->getValue($job) === ''
                && $categoryId->getValue($job) === 'cat-1';
        });
    }

    public function test_dry_run_dispatches_nothing(): void
    {
        Queue::fake();

        G2GCategory::create(['category_id' => 'cat-1', 'service_id' => 'svc-1', 'category_name' => 'Gift Cards']);

        $this->artisan('g2g:sync-products', ['--discover-by-category' => true, '--dry-run' => true])
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    /** The existing brand-based path (no flag) is completely unaffected by the new one. */
    public function test_brand_based_dispatch_still_works_unchanged(): void
    {
        Queue::fake();

        G2GBrand::create(['service_id' => 'svc-1', 'brand_id' => 'brand-1', 'brand_name' => 'Brand One']);

        $this->artisan('g2g:sync-products')->assertSuccessful();

        Queue::assertPushed(ProcessG2GProductsSync::class, function ($job) {
            $ref = new \ReflectionClass($job);

            $serviceId = $ref->getProperty('serviceId');
            $brandId   = $ref->getProperty('brandId');
            $serviceId->setAccessible(true);
            $brandId->setAccessible(true);

            return $serviceId->getValue($job) === 'svc-1' && $brandId->getValue($job) === 'brand-1';
        });
    }
}
