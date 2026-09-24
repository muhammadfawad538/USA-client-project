<?php

namespace Tests\Feature;

use App\Jobs\ProcessG2GProductsSync;
use App\Models\G2GBrand;
use App\Models\G2GProduct;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The products endpoint returned a single page and the job cut whatever came
 * back to the first 200 rows, so a brand with more variants than that lost
 * the rest permanently. This is what proves the fix: every page G2G offers is
 * walked, and a page over 200 rows is kept whole.
 */
class ProcessG2GProductsSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_follows_every_page_until_the_cursor_runs_out(): void
    {
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->with('svc-1', 'brand-1', null, false, null)
                ->once()
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            ['product_id' => 'p-1', 'product_name' => 'Product 1'],
                        ],
                        'after' => 'cursor-2',
                    ],
                ]);

            $mock->shouldReceive('products')
                ->with('svc-1', 'brand-1', null, false, 'cursor-2')
                ->once()
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            ['product_id' => 'p-2', 'product_name' => 'Product 2'],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', 'brand-1', 'Brand One'));

        $this->assertSame(2, G2GProduct::whereIn('product_id', ['p-1', 'p-2'])->count());
    }

    public function test_a_single_page_of_more_than_two_hundred_products_is_not_truncated(): void
    {
        $products = [];
        for ($i = 1; $i <= 250; $i++) {
            $products[] = ['product_id' => "p-{$i}", 'product_name' => "Product {$i}"];
        }

        $this->mock(G2GService::class, function ($mock) use ($products) {
            $mock->shouldReceive('products')
                ->once()
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => $products,
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', 'brand-1', 'Brand One'));

        $this->assertSame(250, G2GProduct::where('service_id', 'svc-1')->count());
    }

    // ----------------------------------------------- category-based discovery

    /**
     * The exact defect found once category discovery started running for real:
     * G2G's /v2/products rejects service_id alongside category_id when no
     * brand_id is present ("service_id is not required when category_id is
     * exists"). Category-only discovery (blank brand, a category set) must
     * never send service_id in the query -- proven here via shouldNotReceive
     * rather than relying on the other tests' exact ->with() match alone.
     * Local writes are unaffected: g2g_products.service_id still records the
     * service this category belongs to, from our own G2GCategory cache, same
     * as every other test in this file already asserts.
     */
    public function test_category_discovery_never_sends_service_id_to_g2g(): void
    {
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')
                ->with('svc-1', \Mockery::any(), \Mockery::any(), \Mockery::any(), \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-egift', false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            [
                                'product_id'   => 'p-google-play',
                                'product_name' => 'Gift Cards > Google Play > US',
                                'brand_id'     => 'brand-google-play',
                                'brand_name'   => 'Google Play',
                            ],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', '', 'Category Discovery', 'cat-egift'));

        // Local storage still records the service, even though the outgoing
        // query to G2G omitted it.
        $this->assertDatabaseHas('g2g_products', [
            'product_id' => 'p-google-play',
            'service_id' => 'svc-1',
        ]);
    }

    /**
     * Blank-detection must not rely on a bare === '' -- a whitespace-only
     * brand id (never produced by this codebase's own dispatch path today,
     * but not something the job itself should trust blindly) is still "no
     * brand" and must still omit service_id from the G2G request.
     */
    public function test_a_whitespace_only_brand_id_is_still_treated_as_category_only_discovery(): void
    {
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')
                ->with('svc-1', \Mockery::any(), \Mockery::any(), \Mockery::any(), \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with('', \Mockery::any(), 'cat-egift', false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => ['product_list' => [], 'after' => null],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', '   ', 'Category Discovery', 'cat-egift'));
    }

    /**
     * The Google Play case, made generic: no brand at all is passed to the job
     * (this is what a category-based discovery dispatch looks like), and the
     * category page returns products from several different brands, the same
     * as any real category does. Each must be stored under its own brand_id --
     * never the job's, which is blank here -- and under the category walked.
     */
    public function test_category_based_discovery_stores_products_under_their_own_brand(): void
    {
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-egift', false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            [
                                'product_id'   => 'p-google-play',
                                'product_name' => 'Gift Cards > Google Play > US',
                                'brand_id'     => 'brand-google-play',
                                'brand_name'   => 'Google Play',
                                'region_name'  => 'US',
                            ],
                            [
                                'product_id'   => 'p-amazon',
                                'product_name' => 'Gift Cards > Amazon > UK',
                                'brand_id'     => 'brand-amazon',
                                'brand_name'   => 'Amazon',
                                'region_name'  => 'UK',
                            ],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', '', 'Category Discovery', 'cat-egift'));

        $this->assertDatabaseHas('g2g_products', [
            'product_id'  => 'p-google-play',
            'service_id'  => 'svc-1',
            'brand_id'    => 'brand-google-play',
            'brand_name'  => 'Google Play',
            'category_id' => 'cat-egift',
        ]);

        $this->assertDatabaseHas('g2g_products', [
            'product_id'  => 'p-amazon',
            'service_id'  => 'svc-1',
            'brand_id'    => 'brand-amazon',
            'brand_name'  => 'Amazon',
            'category_id' => 'cat-egift',
        ]);
    }

    /** A brand discovered this way, past G2G's brand-listing cap, is backfilled into g2g_brands. */
    public function test_products_with_an_unknown_brand_create_the_missing_g2gbrand_record(): void
    {
        $this->assertDatabaseMissing('g2g_brands', ['service_id' => 'svc-1', 'brand_id' => 'brand-google-play']);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-egift', false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            [
                                'product_id'   => 'p-google-play',
                                'product_name' => 'Gift Cards > Google Play > US',
                                'brand_id'     => 'brand-google-play',
                                'brand_name'   => 'Google Play',
                            ],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', '', 'Category Discovery', 'cat-egift'));

        $this->assertDatabaseHas('g2g_brands', [
            'service_id' => 'svc-1',
            'brand_id'   => 'brand-google-play',
            'brand_name' => 'Google Play',
        ]);
    }

    /** An already-known brand's name is simply refreshed, not duplicated. */
    public function test_a_brand_already_known_is_updated_not_duplicated(): void
    {
        G2GBrand::create(['service_id' => 'svc-1', 'brand_id' => 'brand-amazon', 'brand_name' => 'Old Name']);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-retail', false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            [
                                'product_id'   => 'p-amazon',
                                'product_name' => 'Gift Cards > Amazon > UK',
                                'brand_id'     => 'brand-amazon',
                                'brand_name'   => 'Amazon',
                            ],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', '', 'Category Discovery', 'cat-retail'));

        $this->assertSame(1, G2GBrand::where('service_id', 'svc-1')->where('brand_id', 'brand-amazon')->count());
        $this->assertSame('Amazon', G2GBrand::where('service_id', 'svc-1')->where('brand_id', 'brand-amazon')->value('brand_name'));
    }

    /**
     * A product with neither its own brand_id nor a job-level one (category
     * discovery, and the response itself omits brand_id for this row) has
     * nothing to key the NOT NULL g2g_products.brand_id column on -- skipped
     * rather than writing a blank one, generically, the same way a blank
     * product_id is already skipped just above.
     */
    public function test_a_product_with_no_brand_id_anywhere_is_skipped_not_written_blank(): void
    {
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-egift', false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            ['product_id' => 'p-no-brand', 'product_name' => 'Mystery Product'],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', '', 'Category Discovery', 'cat-egift'));

        $this->assertDatabaseMissing('g2g_products', ['product_id' => 'p-no-brand']);
    }

    // -------------------------------------------- brand-based sync unaffected

    /**
     * A brand-based dispatch (the only shape this job used to support) is
     * completely unaffected: every row already shares the job's own brand, so
     * the response's own brand_id/brand_name, when present, agree with it, and
     * when absent (as in the other tests above this section), the fallback to
     * the job's constructor value is exactly the old behaviour.
     */
    public function test_brand_based_dispatch_still_uses_the_dispatched_brand_when_the_response_omits_one(): void
    {
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', null, false, null)
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            ['product_id' => 'p-1', 'product_name' => 'Product 1'],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', 'brand-1', 'Brand One'));

        $this->assertDatabaseHas('g2g_products', [
            'product_id' => 'p-1',
            'brand_id'   => 'brand-1',
            'brand_name' => 'Brand One',
        ]);
    }

    /** A brand-based dispatch also still backfills g2g_brands, harmlessly -- it already knew this brand. */
    public function test_brand_based_dispatch_does_not_break_when_backfilling_its_own_already_known_brand(): void
    {
        G2GBrand::create(['service_id' => 'svc-1', 'brand_id' => 'brand-1', 'brand_name' => 'Brand One']);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->andReturn([
                    'code' => 20000001,
                    'payload' => [
                        'product_list' => [
                            ['product_id' => 'p-1', 'product_name' => 'Product 1'],
                        ],
                        'after' => null,
                    ],
                ]);
        });

        dispatch_sync(new ProcessG2GProductsSync('svc-1', 'brand-1', 'Brand One'));

        $this->assertSame(1, G2GBrand::where('service_id', 'svc-1')->where('brand_id', 'brand-1')->count());
    }
}
