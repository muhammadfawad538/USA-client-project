<?php

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\BundleItem;
use App\Models\Product;
use App\Services\Catalog\StoreCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BundleTest extends TestCase
{
    use RefreshDatabase;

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

    private function bundle(array $attributes = []): Bundle
    {
        return Bundle::create(array_merge([
            'name'         => 'Starter Pack',
            'price_amount' => 45.00,
            'currency'     => 'USD',
            'is_active'    => true,
        ], $attributes));
    }

    // -------------------------------------------------------------- model

    public function test_a_slug_is_generated_from_the_name(): void
    {
        $bundle = $this->bundle(['name' => 'Weekend Warrior Pack']);

        $this->assertSame('weekend-warrior-pack', $bundle->slug);
    }

    public function test_a_duplicate_name_gets_a_unique_slug(): void
    {
        $this->bundle(['name' => 'Starter Pack']);
        $second = $this->bundle(['name' => 'Starter Pack']);

        $this->assertSame('starter-pack-2', $second->slug);
    }

    public function test_a_bundle_holds_its_items(): void
    {
        $bundle = $this->bundle();
        $a = $this->product('Item A');
        $b = $this->product('Item B');
        $c = $this->product('Item C');

        foreach ([$a, $b, $c] as $product) {
            BundleItem::create(['bundle_id' => $bundle->id, 'product_id' => $product->id]);
        }

        $this->assertSame(3, $bundle->items()->count());
    }

    public function test_an_inactive_bundle_is_not_running(): void
    {
        $bundle = $this->bundle(['is_active' => false]);

        $this->assertFalse($bundle->isRunning());
        $this->assertSame(0, Bundle::active()->count());
    }

    public function test_a_bundle_outside_its_window_is_not_running(): void
    {
        $expired = $this->bundle(['ends_at' => now()->subDay()]);
        $future  = $this->bundle(['name' => 'Future Pack', 'starts_at' => now()->addDay()]);

        $this->assertFalse($expired->isRunning());
        $this->assertFalse($future->isRunning());
        $this->assertSame(0, Bundle::active()->count());
    }

    public function test_a_bundle_within_its_window_is_running(): void
    {
        $bundle = $this->bundle(['starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);

        $this->assertTrue($bundle->isRunning());
        $this->assertSame(1, Bundle::active()->count());
    }

    // ---------------------------------------------------------- storefront

    public function test_the_bundles_page_lists_active_bundles(): void
    {
        $bundle = $this->bundle(['name' => 'Starter Pack']);
        $product = $this->product('Cool Game');
        BundleItem::create(['bundle_id' => $bundle->id, 'product_id' => $product->id, 'quantity' => 2]);

        $this->get(route('shop.bundles'))
            ->assertOk()
            ->assertSee('Starter Pack')
            ->assertSee('45.00')
            ->assertSee('Cool Game');
    }

    public function test_an_inactive_bundle_is_not_shown_on_the_storefront(): void
    {
        $this->bundle(['name' => 'Hidden Pack', 'is_active' => false]);

        $this->get(route('shop.bundles'))
            ->assertOk()
            ->assertDontSee('Hidden Pack');
    }

    public function test_the_bundles_page_is_open_to_guests(): void
    {
        $this->get(route('shop.bundles'))->assertOk();
    }
}
