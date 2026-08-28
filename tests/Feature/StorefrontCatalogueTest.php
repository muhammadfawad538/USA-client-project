<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Catalog\StoreCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a shopper on DigVault's own site can see.
 *
 * The rules are the client's, and they apply here and nowhere else. G2G, G2A and
 * Eneba carry the whole catalogue; the storefront is deliberately kept clean and
 * global-first because it is the client's own shop and their own reputation. A buyer
 * shown a key that will not redeem where they live is a refund and a complaint, and
 * the supplier told us the region at import, so it is entirely avoidable.
 *
 * Two things must both hold, and it is easy to build one and lose the other:
 * global stock always shows, and regional stock shows only in its own region.
 */
class StorefrontCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes = []): Product
    {
        $product = Product::create(array_merge([
            'slug'                  => 'amazon-50-eur',
            'name'                  => 'Amazon 50 EUR',
            'store_category'        => StoreCategory::GIFT_CARDS,
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code'           => 'GLOBAL',
            'face_value_amount'     => 50.00,
            'face_value_currency'   => 'EUR',
        ], $attributes));

        // Only what we can actually supply is sellable, so every fixture that should
        // appear needs a routable offer.
        if (($attributes['stocked'] ?? true) !== false) {
            SupplierProductOffer::create([
                'product_id'      => $product->id,
                'supplier_key'    => 'relograde',
                'supplier_sku'    => $product->slug,
                'cost_price'      => 40.00,
                'cost_price_usd'  => 40.00,
                'currency'        => 'EUR',
                'stock_available' => true,
            ]);
        }

        return $product;
    }

    private function regional(string $region, array $attributes = []): Product
    {
        return $this->product(array_merge([
            'slug'                  => 'amazon-50-'.strtolower($region),
            'name'                  => 'Amazon 50 '.$region,
            'storefront_visibility' => StoreCategory::VISIBLE_IN_REGION,
            'region_code'           => $region,
        ], $attributes));
    }

    // ---------------------------------------------------------- the rules

    /** The default: only what anyone, anywhere, can redeem. */
    public function test_a_visitor_with_no_region_sees_only_worldwide_products(): void
    {
        $this->product();
        $this->regional('DE');

        $this->get(route('shop.category', StoreCategory::GIFT_CARDS))
            ->assertOk()
            ->assertSee('Amazon 50 EUR')
            ->assertDontSee('Amazon 50 DE');
    }

    /** Choosing a region adds its stock. */
    public function test_choosing_a_region_reveals_that_regions_products(): void
    {
        $this->product();
        $this->regional('DE');

        $this->post(route('shop.region'), ['region' => 'DE']);

        $this->get(route('shop.category', StoreCategory::GIFT_CARDS))
            ->assertOk()
            ->assertSee('Amazon 50 DE');
    }

    /**
     * The client's exact words: "Global Products always show, regardless of the
     * toggle state." The toggle adds; it never takes the global catalogue away.
     */
    public function test_global_products_still_show_once_a_region_is_chosen(): void
    {
        $this->product();
        $this->regional('DE');

        $this->post(route('shop.region'), ['region' => 'DE']);

        $this->get(route('shop.category', StoreCategory::GIFT_CARDS))
            ->assertOk()
            ->assertSee('Amazon 50 EUR');
    }

    /** One region's stock does not leak into another's. */
    public function test_another_regions_products_stay_hidden(): void
    {
        $this->regional('DE');
        $this->regional('FR');

        $this->post(route('shop.region'), ['region' => 'DE']);

        $this->get(route('shop.category', StoreCategory::GIFT_CARDS))
            ->assertOk()
            ->assertSee('Amazon 50 DE')
            ->assertDontSee('Amazon 50 FR');
    }

    /** A product held back by the category rules never reaches the shop at all. */
    public function test_a_hidden_product_is_never_shown(): void
    {
        $this->product([
            'slug'                  => 'cyberpunk-de',
            'name'                  => 'Cyberpunk 2077 DE',
            'store_category'        => StoreCategory::GAME_KEYS,
            'storefront_visibility' => StoreCategory::HIDDEN,
            'region_code'           => 'DE',
        ]);

        $this->post(route('shop.region'), ['region' => 'DE']);

        $this->get(route('shop.category', StoreCategory::GAME_KEYS))
            ->assertOk()
            ->assertDontSee('Cyberpunk 2077 DE');
    }

    /** Nothing is advertised that no supplier can fulfil. */
    public function test_a_product_with_no_supplier_stock_is_not_listed(): void
    {
        $this->product(['stocked' => false]);

        $this->get(route('shop.category', StoreCategory::GIFT_CARDS))
            ->assertOk()
            ->assertDontSee('Amazon 50 EUR');
    }

    // -------------------------------------------------------- product page

    public function test_a_visible_product_has_a_page(): void
    {
        $this->product();

        $this->get(route('shop.product', 'amazon-50-eur'))
            ->assertOk()
            ->assertSee('Amazon 50 EUR')
            ->assertSee('Worldwide')          // the region fact
            ->assertSee('In stock');
    }

    /**
     * A direct link is not a way around the rule.
     *
     * Filtering the grid but serving the page anyway would let a region-locked key be
     * bought by someone who cannot redeem it, which is the exact complaint the rule
     * exists to prevent.
     */
    public function test_a_product_outside_the_visitors_region_is_not_reachable_by_url(): void
    {
        $this->regional('DE');

        $this->get(route('shop.product', 'amazon-50-de'))->assertNotFound();
    }

    public function test_that_same_product_is_reachable_once_the_region_matches(): void
    {
        $this->regional('DE');

        $this->post(route('shop.region'), ['region' => 'DE']);

        $this->get(route('shop.product', 'amazon-50-de'))->assertOk();
    }

    /** A region-locked product says so on its own page, not just in the filtering. */
    public function test_a_regional_product_states_its_region(): void
    {
        $this->regional('DE');
        $this->post(route('shop.region'), ['region' => 'DE']);

        $this->get(route('shop.product', 'amazon-50-de'))
            ->assertOk()
            ->assertSee('Region lock warning')
            // Named in full, not abbreviated. "Germany only" is a warning somebody
            // acts on; "DE only" is not, which is exactly why the client asked.
            ->assertSee('strictly locked to Germany')
            ->assertSee('Germany only');
    }

    // ------------------------------------------------------------- pricing

    public function test_a_price_is_shown_in_the_retail_currency(): void
    {
        config(['services.pricing.retail_currency' => 'EUR']);
        $this->product();

        $this->get(route('shop.product', 'amazon-50-eur'))
            ->assertOk()
            ->assertSee('EUR');
    }

    /**
     * A currency with no published rate is refused rather than shown at a guess.
     *
     * The price is the one number on this site a customer acts on, so it is the last
     * place to invent anything.
     */
    public function test_an_unknown_currency_is_refused(): void
    {
        config(['services.currency_rates' => []]);
        $this->product();

        $this->post(route('shop.currency'), ['currency' => 'XYZ'])
            ->assertRedirect();

        $this->get(route('shop.home'))->assertSee('No published exchange rate');
    }

    // ---------------------------------------------------------- navigation

    public function test_the_home_page_lists_the_categories_it_sells(): void
    {
        $response = $this->get(route('shop.home'))->assertOk();

        foreach (StoreCategory::storefrontCategories() as $definition) {
            $response->assertSee($definition['label']);
        }
    }

    /**
     * And not the ones the client took off the shop on 25 Aug. A category in the menu
     * leading to an empty page reads as a broken shop.
     */
    public function test_the_home_page_hides_categories_sold_only_on_marketplaces(): void
    {
        $this->get(route('shop.home'))
            ->assertOk()
            ->assertDontSee('Telecommunications')
            ->assertDontSee('eSIM');
    }

    public function test_a_category_sold_only_on_marketplaces_has_no_page(): void
    {
        $this->get(route('shop.category', StoreCategory::ESIMS))->assertNotFound();
        $this->get(route('shop.category', StoreCategory::TELECOMMUNICATIONS))->assertNotFound();
    }

    public function test_an_unknown_category_is_not_found(): void
    {
        $this->get(route('shop.category', 'nonsense'))->assertNotFound();
    }

    public function test_search_finds_a_visible_product(): void
    {
        $this->product();

        $this->get(route('shop.search', ['q' => 'Amazon']))
            ->assertOk()
            ->assertSee('Amazon 50 EUR');
    }

    /** Search obeys the same visibility rules as everything else. */
    public function test_search_does_not_reveal_other_regions_stock(): void
    {
        $this->regional('DE');

        $this->get(route('shop.search', ['q' => 'Amazon']))
            ->assertOk()
            ->assertDontSee('Amazon 50 DE');
    }

    /** Region and currency are independent, which the client asked for explicitly. */
    public function test_changing_currency_does_not_change_which_stock_is_shown(): void
    {
        $this->product();
        $this->regional('DE');

        $this->post(route('shop.region'), ['region' => 'DE']);
        $this->post(route('shop.currency'), ['currency' => 'USD']);

        $this->get(route('shop.category', StoreCategory::GIFT_CARDS))
            ->assertOk()
            ->assertSee('Amazon 50 DE');
    }
}
