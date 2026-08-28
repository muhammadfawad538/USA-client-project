<?php

namespace Tests\Feature;

use App\Models\MarkupRule;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The budget shelf, from the client's 28 Aug brief.
 *
 * The thing that can quietly go wrong here is the promise in the heading. The query
 * has the supplier's cost, the shopper is quoted a marked up price, and if the two
 * are not reconciled a page headed "under 5" shows something at six.
 */
class BudgetShelfTest extends TestCase
{
    use RefreshDatabase;

    private function sellable(string $name, float $cost): Product
    {
        $product = Product::create([
            'unified_key'    => 'k|'.$name,
            'name'           => $name,
            'slug'           => str($name)->slug()->toString(),
            'store_category' => StoreCategory::GAME_KEYS,
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'price_amount'   => $cost,
            'price_currency' => 'EUR',
            'is_available'   => true,
            'is_preorder'    => false,
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'keybin',
            'supplier_sku'    => 'sku-'.$product->id,
            'cost_price'      => $cost,
            'currency'        => 'EUR',
            'stock_available' => true,
            'is_paused'       => false,
            'last_synced_at'  => now(),
        ]);

        return $product;
    }

    public function test_the_page_loads(): void
    {
        $this->get(route('shop.budget'))->assertOk()->assertSee('Stretch it further');
    }

    /** Cheapest first is the whole point of the shelf. */
    public function test_products_come_back_cheapest_first(): void
    {
        $this->sellable('Dear one', 40.0);
        $this->sellable('Cheap one', 1.0);
        $this->sellable('Middling one', 8.0);

        $found = app(StorefrontCatalog::class)->budget(null, [])->pluck('name')->all();

        $this->assertSame(['Cheap one', 'Middling one', 'Dear one'], $found);
    }

    /**
     * The promise in the heading has to hold against the *sell* price.
     *
     * With a 30% rule in play, a product costing 4.50 sells at 5.85. A ceiling of 5
     * that divided only the default 20% out would let it through.
     */
    public function test_nothing_priced_above_the_ceiling_comes_back(): void
    {
        MarkupRule::create([
            'name'              => 'Steep',
            'markup_percentage' => 30.0,
            'min_discount'      => 0,
            'max_discount'      => 100,
            'is_active'         => true,
        ]);

        $this->sellable('Just under', 3.0);
        $this->sellable('Would breach at thirty percent', 4.50);

        $found = app(StorefrontCatalog::class)->budget(null, ['under' => 5])->pluck('name')->all();

        $this->assertContains('Just under', $found);
        $this->assertNotContains('Would breach at thirty percent', $found);
    }

    /** No ceiling means everything, still cheapest first. */
    public function test_without_a_ceiling_everything_is_offered(): void
    {
        $this->sellable('Cheap', 1.0);
        $this->sellable('Dear', 90.0);

        $this->assertCount(2, app(StorefrontCatalog::class)->budget(null, []));
    }

    /** A product with no price cannot be ranked on price, so it is left out. */
    public function test_a_product_with_no_price_is_not_listed(): void
    {
        $this->sellable('Priced', 5.0);
        $unpriced = $this->sellable('Unpriced', 0.0);

        $found = app(StorefrontCatalog::class)->budget(null, [])->pluck('name')->all();

        $this->assertSame(['Priced'], $found);
    }

    public function test_it_can_be_narrowed_to_one_category(): void
    {
        $this->sellable('A game', 2.0);

        $card = $this->sellable('A card', 3.0);
        $card->forceFill(['store_category' => StoreCategory::GIFT_CARDS])->save();

        $found = app(StorefrontCatalog::class)
            ->budget(null, ['category' => StoreCategory::GIFT_CARDS])->pluck('name')->all();

        $this->assertSame(['A card'], $found);
    }

    public function test_the_shop_links_to_it(): void
    {
        $this->get(route('shop.home'))->assertOk()->assertSee(route('shop.budget'));
    }
}
