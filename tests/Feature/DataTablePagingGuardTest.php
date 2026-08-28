<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A table endpoint can never be asked for the whole catalogue.
 *
 * The products endpoint returned every matching row when the request omitted a page
 * size. With twenty-two thousand products that exhausted PHP's memory and the table
 * showed nothing at all.
 *
 * The client-side half of the fix was to ask for server-side paging. This is the
 * half that holds regardless: a stale cached script, a bookmarked URL or a hand-made
 * request still cannot bring the site down.
 */
class DataTablePagingGuardTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function seedProducts(int $count): void
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'slug'           => 'product-'.$i,
                'name'           => 'Product '.$i,
                'price_incl_vat' => 10.00,
                'price_currency' => 'usd',
                'created_at'     => now(),
                'updated_at'     => now(),
            ];
        }

        Product::insert($rows);
    }

    /** The exact shape the stale script sent: filters, but no paging. */
    public function test_a_request_without_a_page_size_returns_a_bounded_page(): void
    {
        $this->seedProducts(60);

        $response = $this->actingAs($this->admin())
            ->get(route('admin.products.data').'?start_date=&end_date=&brand_id=&status=')
            ->assertOk();

        $data = $response->json();

        $this->assertSame(60, $data['recordsTotal']);
        $this->assertCount(25, $data['data'], 'A missing page size must not mean every row');
    }

    /** DataTables sends -1 for "all". That is the case this exists to stop. */
    public function test_asking_for_every_row_is_refused_politely(): void
    {
        $this->seedProducts(60);

        $data = $this->actingAs($this->admin())
            ->get(route('admin.products.data').'?draw=1&start=0&length=-1')
            ->assertOk()
            ->json();

        $this->assertCount(25, $data['data']);
    }

    /** An absurd page size is capped rather than honoured. */
    public function test_an_oversized_page_is_capped(): void
    {
        $this->seedProducts(60);

        $data = $this->actingAs($this->admin())
            ->get(route('admin.products.data').'?draw=1&start=0&length=100000')
            ->assertOk()
            ->json();

        $this->assertLessThanOrEqual(500, count($data['data']));
    }

    /** A normal request is untouched. */
    public function test_a_normal_paged_request_is_honoured(): void
    {
        $this->seedProducts(60);

        $data = $this->actingAs($this->admin())
            ->get(route('admin.products.data').'?draw=1&start=0&length=10')
            ->assertOk()
            ->json();

        $this->assertCount(10, $data['data']);
        $this->assertSame(60, $data['recordsTotal']);
    }

    /** Paging actually moves rather than returning the first page every time. */
    public function test_paging_offsets_correctly(): void
    {
        $this->seedProducts(60);

        $first = $this->actingAs($this->admin())
            ->get(route('admin.products.data').'?draw=1&start=0&length=5')->json('data');

        $second = $this->actingAs($this->admin())
            ->get(route('admin.products.data').'?draw=2&start=5&length=5')->json('data');

        $this->assertNotSame(
            array_column($first, 'id'),
            array_column($second, 'id'),
            'The second page must not repeat the first'
        );
    }

    /** The guard applies to the other table endpoints too, not just products. */
    public function test_the_guard_covers_the_other_tables(): void
    {
        foreach (['admin.orders.data', 'admin.suppliers.data'] as $route) {
            $data = $this->actingAs($this->admin())->get(route($route))->assertOk()->json();

            $this->assertLessThanOrEqual(25, count($data['data'] ?? []), $route.' returned an unbounded page');
        }
    }
}
