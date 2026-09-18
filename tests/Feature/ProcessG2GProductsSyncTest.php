<?php

namespace Tests\Feature;

use App\Jobs\ProcessG2GProductsSync;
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
}
