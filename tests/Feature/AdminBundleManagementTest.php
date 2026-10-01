<?php

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\StoreCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin bundle CRUD -- the client's exactly-three-products rule is enforced here,
 * the only place a bundle's product list is written.
 */
class AdminBundleManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function product(string $name): Product
    {
        return Product::create([
            'slug'                  => \Illuminate\Support\Str::slug($name).'-'.\Illuminate\Support\Str::random(6),
            'name'                  => $name,
            'store_category'        => StoreCategory::GIFT_CARDS,
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code'           => 'GLOBAL',
            'brand_name'            => 'amazon',
        ]);
    }

    private function threeProducts(): array
    {
        return [$this->product('A')->id, $this->product('B')->id, $this->product('C')->id];
    }

    public function test_an_admin_can_create_a_bundle_with_exactly_three_products(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.bundles.store'), [
                'name'         => 'Starter Pack',
                'price_amount' => 45.00,
                'currency'     => 'USD',
                'is_active'    => 1,
                'items'        => $this->threeProducts(),
            ])
            ->assertRedirect(route('admin.bundles.index'));

        $bundle = Bundle::sole();
        $this->assertSame('Starter Pack', $bundle->name);
        $this->assertSame(3, $bundle->items()->count());
    }

    public function test_fewer_than_three_products_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.bundles.store'), [
                'name'         => 'Too Few',
                'price_amount' => 10.00,
                'currency'     => 'USD',
                'items'        => [$this->product('A')->id, $this->product('B')->id],
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame(0, Bundle::count());
    }

    public function test_more_than_three_products_is_rejected(): void
    {
        $ids = $this->threeProducts();
        $ids[] = $this->product('D')->id;

        $this->actingAs($this->admin())
            ->post(route('admin.bundles.store'), [
                'name'         => 'Too Many',
                'price_amount' => 10.00,
                'currency'     => 'USD',
                'items'        => $ids,
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame(0, Bundle::count());
    }

    public function test_a_duplicate_product_in_the_same_bundle_is_rejected(): void
    {
        $a = $this->product('A')->id;
        $b = $this->product('B')->id;

        $this->actingAs($this->admin())
            ->post(route('admin.bundles.store'), [
                'name'         => 'Duplicated',
                'price_amount' => 10.00,
                'currency'     => 'USD',
                'items'        => [$a, $a, $b],
            ])
            ->assertSessionHasErrors('items.0');

        $this->assertSame(0, Bundle::count());
    }

    public function test_an_end_before_the_start_is_rejected(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.bundles.store'), [
                'name'         => 'Backwards',
                'price_amount' => 10.00,
                'currency'     => 'USD',
                'starts_at'    => now()->addWeek()->toDateString(),
                'ends_at'      => now()->toDateString(),
                'items'        => $this->threeProducts(),
            ])
            ->assertSessionHasErrors('ends_at');
    }

    public function test_updating_replaces_the_product_list(): void
    {
        $bundle = Bundle::create(['name' => 'Pack', 'price_amount' => 20.00, 'currency' => 'USD', 'is_active' => true]);
        foreach ($this->threeProducts() as $id) {
            $bundle->items()->create(['product_id' => $id]);
        }

        $newItems = $this->threeProducts();

        $this->actingAs($this->admin())
            ->put(route('admin.bundles.update', $bundle), [
                'name'         => 'Pack',
                'price_amount' => 20.00,
                'currency'     => 'USD',
                'is_active'    => 1,
                'items'        => $newItems,
            ])
            ->assertRedirect();

        $this->assertSame(3, $bundle->items()->count());
        $this->assertSame($newItems, $bundle->items()->pluck('product_id')->all());
    }

    public function test_an_admin_can_toggle_a_bundle_active(): void
    {
        $bundle = Bundle::create(['name' => 'Pack', 'price_amount' => 20.00, 'currency' => 'USD', 'is_active' => true]);

        $this->actingAs($this->admin())->post(route('admin.bundles.toggle', $bundle))->assertRedirect();

        $this->assertFalse($bundle->fresh()->is_active);
    }

    public function test_support_cannot_manage_bundles(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPPORT]))
            ->get(route('admin.bundles.index'))
            ->assertRedirect(route('admin.support.index'));
    }

    public function test_the_screen_needs_a_login(): void
    {
        $this->get(route('admin.bundles.index'))->assertRedirect();
    }
}
