<?php

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\BundleItem;
use App\Models\CartItem;
use App\Models\Product;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\BasketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Adding a promotional bundle to the basket as one group, not three unrelated
 * lines -- BasketService::addBundle() re-checks eligibility itself rather than
 * trusting whatever built the Bundle, the same "never trust where it came from"
 * rule add() already applies to a single product.
 */
class BundleCartTest extends TestCase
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

    private function bundleWithItems(int $count, array $overrides = []): Bundle
    {
        $bundle = Bundle::create(array_merge([
            'name'         => 'Starter Pack',
            'price_amount' => 30.00,
            'currency'     => 'USD',
            'is_active'    => true,
        ], $overrides));

        for ($i = 0; $i < $count; $i++) {
            BundleItem::create(['bundle_id' => $bundle->id, 'product_id' => $this->product("Item {$i}")->id]);
        }

        return $bundle;
    }

    private function basket(): BasketService
    {
        return app(BasketService::class);
    }

    public function test_an_eligible_bundle_with_exactly_three_items_can_be_added(): void
    {
        $bundle = $this->bundleWithItems(3);

        $items = $this->basket()->addBundle($bundle);

        $this->assertNotNull($items);
        $this->assertCount(3, $items);
        $this->assertSame(3, CartItem::where('bundle_id', $bundle->id)->count());
    }

    /** The three shares sum back to exactly the bundle's own price -- no rounding gain or loss. */
    public function test_the_three_lines_sum_to_the_bundles_own_price(): void
    {
        $bundle = $this->bundleWithItems(3, ['price_amount' => 10.00]);

        $this->basket()->addBundle($bundle);

        $total = CartItem::where('bundle_id', $bundle->id)->sum('unit_price');
        $this->assertSame('10.00', number_format((float) $total, 2));
    }

    public function test_a_bundle_with_fewer_than_three_items_cannot_be_added(): void
    {
        $bundle = $this->bundleWithItems(2);

        $this->assertNull($this->basket()->addBundle($bundle));
        $this->assertSame(0, CartItem::count());
    }

    public function test_a_bundle_with_more_than_three_items_cannot_be_added(): void
    {
        $bundle = $this->bundleWithItems(4);

        $this->assertNull($this->basket()->addBundle($bundle));
        $this->assertSame(0, CartItem::count());
    }

    public function test_an_inactive_bundle_cannot_be_added(): void
    {
        $bundle = $this->bundleWithItems(3, ['is_active' => false]);

        $this->assertNull($this->basket()->addBundle($bundle));
    }

    public function test_an_expired_bundle_cannot_be_added(): void
    {
        $bundle = $this->bundleWithItems(3, ['ends_at' => now()->subDay()]);

        $this->assertNull($this->basket()->addBundle($bundle));
    }

    public function test_a_bundle_not_yet_started_cannot_be_added(): void
    {
        $bundle = $this->bundleWithItems(3, ['starts_at' => now()->addDay()]);

        $this->assertNull($this->basket()->addBundle($bundle));
    }

    /**
     * evenShares() splits the bundle's price into one flat share per item, not
     * per unit -- a quantity of 2 on one line would make Cart::total() exceed
     * the bundle's own configured price. Rejected rather than mispriced.
     */
    public function test_a_bundle_with_an_item_quantity_other_than_one_cannot_be_added(): void
    {
        $bundle = $this->bundleWithItems(3);
        $bundle->items->first()->update(['quantity' => 2]);

        $this->assertNull($this->basket()->addBundle($bundle));
        $this->assertSame(0, CartItem::count());
    }

    public function test_the_same_bundle_cannot_be_added_twice(): void
    {
        $bundle = $this->bundleWithItems(3);

        $this->basket()->addBundle($bundle);
        $second = $this->basket()->addBundle($bundle);

        $this->assertNull($second);
        $this->assertSame(3, CartItem::where('bundle_id', $bundle->id)->count());
    }

    // ------------------------------------------------------ grouping/removal

    public function test_removing_one_bundled_line_removes_the_whole_group(): void
    {
        $bundle = $this->bundleWithItems(3);
        $items  = $this->basket()->addBundle($bundle);

        $this->basket()->remove($items[0]->id);

        $this->assertSame(0, CartItem::where('bundle_id', $bundle->id)->count());
    }

    public function test_a_bundled_lines_quantity_cannot_be_changed_on_its_own(): void
    {
        $bundle = $this->bundleWithItems(3);
        $items  = $this->basket()->addBundle($bundle);

        $this->basket()->updateQuantity($items[0]->id, 5);

        $this->assertSame(1, $items[0]->fresh()->quantity, 'A bundle line must not drift away from the group it belongs to');
    }

    /** An ordinary product added separately is never swept up by a bundle removal. */
    public function test_an_unrelated_normal_item_is_not_removed_with_a_bundle(): void
    {
        $bundle  = $this->bundleWithItems(3);
        $product = $this->product('Standalone');

        $cart = $this->basket()->current();
        $cart->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 9.99, 'currency' => 'USD']);

        $bundleItems = $this->basket()->addBundle($bundle);
        $this->basket()->remove($bundleItems[0]->id);

        $this->assertSame(1, CartItem::whereNull('bundle_id')->count());
    }

    // -------------------------------------------------------------- HTTP

    public function test_adding_a_bundle_via_the_route_redirects_to_the_basket(): void
    {
        $bundle = $this->bundleWithItems(3);

        $this->post(route('shop.basket.add-bundle', $bundle))
            ->assertRedirect(route('shop.basket'));

        $this->assertSame(3, CartItem::where('bundle_id', $bundle->id)->count());
    }

    public function test_an_ineligible_bundle_via_the_route_shows_a_notice_and_adds_nothing(): void
    {
        $bundle = $this->bundleWithItems(2);

        $this->post(route('shop.basket.add-bundle', $bundle))
            ->assertRedirect()
            ->assertSessionHas('storefront_notice');

        $this->assertSame(0, CartItem::count());
    }
}
