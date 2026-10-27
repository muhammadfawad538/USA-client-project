<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Models\User;
use App\Services\Pricing\PricingEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a product costs, and what we would sell it for.
 *
 * The client found products showing a cost of 0.00 while their suppliers were
 * quoting real prices. The cause was `products.price_amount`, a denormalised column
 * written by whichever supplier sync last touched the row, which goes stale as soon
 * as an offer is retired. Worse, the pricing engine read the same column, so those
 * products were being priced from zero rather than merely displayed wrong.
 *
 * The offers are the truth. These pin that.
 */
class ProductPricingDisplayTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes = []): Product
    {
        return Product::create(array_merge([
            'slug'                => 'amazon-de-5-eur',
            'name'                => 'Amazon.de 5 EUR',
            'face_value_amount'   => 5.00,
            'face_value_currency' => 'EUR',
            'price_amount'        => 0,     // the stale column, as found in production
            'price_currency'      => null,
        ], $attributes));
    }

    private function offer(Product $product, array $attributes = []): SupplierProductOffer
    {
        return SupplierProductOffer::create(array_merge([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'amazon-de-eur-5',
            'cost_price'      => 5.10,
            'cost_price_usd'  => 5.10,
            'currency'        => 'EUR',
            'stock_available' => true,
            'is_paused'       => false,
        ], $attributes));
    }

    // ------------------------------------------------------- the real cost

    /** The bug the client spotted, directly. */
    public function test_a_products_cost_comes_from_its_offer_not_the_stale_column(): void
    {
        $product = $this->product();
        $this->offer($product);

        $this->assertSame(5.10, $product->fresh()->sourcedCost());
        $this->assertSame('EUR', $product->fresh()->sourcedCurrency());
    }

    /** The cheapest available supplier is the one a purchase would use. */
    public function test_the_cheapest_available_offer_wins(): void
    {
        $product = $this->product();
        $this->offer($product, ['supplier_key' => 'relograde', 'supplier_sku' => 'a', 'cost_price' => 5.10, 'cost_price_usd' => 5.10]);
        $this->offer($product, ['supplier_key' => 'zendit', 'supplier_sku' => 'b', 'cost_price' => 4.50, 'cost_price_usd' => 4.50]);

        $this->assertSame(4.50, $product->fresh()->sourcedCost());
    }

    /**
     * Comparing the raw cost_price picks whichever currency happens to have the
     * smaller number, not the cheaper offer -- the exact bug a client-reported
     * false "this order would lose money" hold traced back to (PurchasePreflight
     * reads sourcedCost()/sourcedCurrency(), which read bestOffer()). cost_price_usd
     * is the one SupplierRoutingEngine's real purchase routing already sorts by;
     * bestOffer() must agree with it.
     */
    public function test_the_cheapest_offer_by_currency_normalised_cost_wins_not_the_smaller_raw_number(): void
    {
        $product = $this->product();
        // Raw number is smaller, but it is USD -- genuinely the pricier offer once
        // converted.
        $this->offer($product, ['supplier_key' => 'relograde', 'supplier_sku' => 'a', 'cost_price' => 4.00, 'currency' => 'USD', 'cost_price_usd' => 4.00]);
        $this->offer($product, ['supplier_key' => 'zendit', 'supplier_sku' => 'b', 'cost_price' => 4.50, 'currency' => 'EUR', 'cost_price_usd' => 3.60]);

        $offer = $product->fresh()->bestOffer();

        $this->assertSame('zendit', $offer->supplier_key, 'The EUR offer is actually cheaper once normalised, despite the larger raw number');
    }

    /** A cheaper offer nobody can fulfil is not a price. */
    public function test_an_out_of_stock_offer_is_ignored(): void
    {
        $product = $this->product();
        $this->offer($product, ['supplier_key' => 'zendit', 'supplier_sku' => 'b', 'cost_price' => 1.00, 'stock_available' => false]);
        $this->offer($product, ['supplier_key' => 'relograde', 'supplier_sku' => 'a', 'cost_price' => 5.10]);

        $this->assertSame(5.10, $product->fresh()->sourcedCost());
    }

    /** A paused supplier is excluded for the same reason. */
    public function test_a_paused_offer_is_ignored(): void
    {
        $product = $this->product();
        $this->offer($product, ['supplier_key' => 'zendit', 'supplier_sku' => 'b', 'cost_price' => 1.00, 'is_paused' => true]);
        $this->offer($product, ['supplier_key' => 'relograde', 'supplier_sku' => 'a', 'cost_price' => 5.10]);

        $this->assertSame(5.10, $product->fresh()->sourcedCost());
    }

    /**
     * 105 products in the review environment had no offer at all. They are not
     * priceable, and saying so beats showing a stale figure as if it were current.
     */
    public function test_a_product_with_no_offer_has_no_price_rather_than_zero(): void
    {
        $product = $this->product();

        $this->assertNull($product->sourcedCost());
        $this->assertFalse($product->hasLiveSupply());
    }

    // ------------------------------------------------------------ pricing

    /**
     * The important one. A zero in the stale column was reaching the pricing
     * engine, so these products were priced from nothing.
     */
    public function test_the_pricing_engine_prices_from_the_offer_not_the_stale_column(): void
    {
        $product = $this->product();
        $this->offer($product);

        $result = app(PricingEngine::class)->price($product->fresh());

        $this->assertSame(5.10, $result->cost, 'Priced from the supplier offer');
        $this->assertGreaterThan(5.10, $result->listPrice, 'A markup must be applied to a real cost');
    }

    /** Products that predate the multi-supplier catalogue still price sensibly. */
    public function test_a_product_with_no_offers_falls_back_to_its_stored_price(): void
    {
        $product = $this->product(['price_amount' => 12.00, 'price_currency' => 'EUR']);

        $this->assertSame(12.00, app(PricingEngine::class)->price($product)->cost);
    }

    // ------------------------------------------------------------- screen

    /** The sell price must be visible without a product having been listed first. */
    public function test_the_products_screen_shows_a_sell_price_before_anything_is_listed(): void
    {
        $product = $this->product();
        $this->offer($product);

        $html = $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10')
            ->assertOk()
            ->json('data.0.supplier_price');

        $this->assertStringContainsString('Sell Price', $html);
        $this->assertStringContainsString('5.10', $html, 'The real supplier cost, not 0.00');
        $this->assertStringNotContainsString('0.00 EUR', $html);
    }

    /** A product nothing supplies says so rather than showing a bare zero. */
    public function test_the_screen_says_when_there_is_no_supplier_stock(): void
    {
        $this->product();

        $html = $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10')
            ->assertOk()
            ->json('data.0.supplier_price');

        $this->assertStringContainsString('No supplier stock', $html);
    }

    /** Which supplier carries it, since four catalogues now feed one list. */
    public function test_the_screen_shows_which_suppliers_carry_a_product(): void
    {
        $product = $this->product();
        $this->offer($product, ['supplier_key' => 'relograde', 'supplier_sku' => 'a']);
        $this->offer($product, ['supplier_key' => 'zendit', 'supplier_sku' => 'b']);

        $html = $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10')
            ->assertOk()
            ->json('data.0.suppliers');

        $this->assertStringContainsString('Relograde', $html);
        $this->assertStringContainsString('Zendit', $html);
    }

    /** Filtering by supplier, which the client asked for. */
    public function test_products_can_be_filtered_by_supplier(): void
    {
        $a = $this->product(['slug' => 'a', 'name' => 'From Relograde']);
        $this->offer($a, ['supplier_key' => 'relograde', 'supplier_sku' => 'sku-a']);

        $b = $this->product(['slug' => 'b', 'name' => 'From Zendit']);
        $this->offer($b, ['supplier_key' => 'zendit', 'supplier_sku' => 'sku-b']);

        $data = $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10&supplier=zendit')
            ->assertOk()
            ->json();

        $this->assertSame(1, $data['recordsFiltered']);
        $this->assertStringContainsString('From Zendit', $data['data'][0]['name']);
    }

    // -------------------------------------------------------------- search

    /**
     * The search box has to actually search.
     *
     * A shared table setting disabled searching on every column that did not name a
     * database column, which was all of them, so typing a keyword returned the whole
     * catalogue and reset to page one. The client found it before any test did.
     */
    public function test_the_search_box_filters_the_catalogue(): void
    {
        $this->product(['slug' => 'netflix', 'name' => 'Netflix 25 EUR']);
        $this->product(['slug' => 'spotify', 'name' => 'Spotify 10 EUR']);

        $data = $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10'
                .'&columns%5B0%5D%5Bdata%5D=name&columns%5B0%5D%5Bname%5D=name'
                .'&columns%5B0%5D%5Bsearchable%5D=true&columns%5B0%5D%5Borderable%5D=true'
                .'&search%5Bvalue%5D=Netflix&search%5Bregex%5D=false')
            ->assertOk()
            ->json();

        $this->assertSame(1, $data['recordsFiltered'], 'Searching must narrow the result');
        $this->assertStringContainsString('Netflix', $data['data'][0]['name']);
    }

    /** A search matching nothing returns nothing, rather than everything. */
    public function test_a_search_with_no_matches_returns_none(): void
    {
        $this->product(['slug' => 'netflix', 'name' => 'Netflix 25 EUR']);

        $data = $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('admin.products.data').'?draw=1&start=0&length=10'
                .'&columns%5B0%5D%5Bdata%5D=name&columns%5B0%5D%5Bname%5D=name'
                .'&columns%5B0%5D%5Bsearchable%5D=true&columns%5B0%5D%5Borderable%5D=true'
                .'&search%5Bvalue%5D=nothing-like-this&search%5Bregex%5D=false')
            ->assertOk()
            ->json();

        $this->assertSame(0, $data['recordsFiltered']);
    }
}
