<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Pricing\PricingEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One retail currency across the marketplaces.
 *
 * The client's instruction of 21 Aug: most suppliers quote in euros, so everything
 * should be sold in euros regardless of what it was bought in.
 *
 * Only the sell side converts. The cost stays in whatever the supplier actually
 * charges, because the invoices and the NZD tax figures are built on that and
 * rewriting it would break the trail back to what was really paid.
 */
class RetailCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.pricing.retail_currency' => 'EUR',
            // 1 USD = 0.90 EUR, pinned so the test does not depend on a live feed.
            'services.currency_rates'          => ['EUR' => 0.90],
            'services.currency.auto_fetch'     => false,
            'services.currency.buffer_percent' => 0,
        ]);
    }

    private function productCostingIn(string $currency, float $cost): Product
    {
        $product = Product::create([
            'slug'                => 'card-'.strtolower($currency),
            'name'                => 'Card '.$currency,
            'face_value_amount'   => $cost * 1.2,
            'face_value_currency' => $currency,
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-'.strtolower($currency),
            'cost_price'      => $cost,
            'currency'        => $currency,
            'stock_available' => true,
            'is_paused'       => false,
        ]);

        return $product->fresh();
    }

    /** A euro product is already in the retail currency and is left alone. */
    public function test_a_euro_product_is_priced_in_euros(): void
    {
        $result = app(PricingEngine::class)->price($this->productCostingIn('EUR', 10.00));

        $this->assertSame('EUR', $result->listCurrency);
        $this->assertSame('EUR', $result->costCurrency);
        $this->assertGreaterThan(10.00, $result->listPrice);
    }

    /** A dollar product sells in euros while its cost stays in dollars. */
    public function test_a_dollar_product_sells_in_euros_but_costs_in_dollars(): void
    {
        $result = app(PricingEngine::class)->price($this->productCostingIn('USD', 10.00));

        $this->assertSame('EUR', $result->listCurrency, 'Retail is standardised');
        $this->assertSame('USD', $result->costCurrency, 'The cost keeps the supplier currency');
        $this->assertSame(10.00, $result->cost, 'The cost figure itself is not rewritten');
    }

    /** The converted price is the native price at the published rate. */
    public function test_the_retail_price_is_converted_at_the_published_rate(): void
    {
        $result = app(PricingEngine::class)->price($this->productCostingIn('USD', 10.00));

        // 10 USD at 20% markup is 12 USD, which at 0.90 is 10.80 EUR.
        $this->assertEqualsWithDelta(10.80, $result->listPrice, 0.05);
    }

    /** Profit figures move with the price, or the margin would read wrong. */
    public function test_profit_figures_are_converted_with_the_price(): void
    {
        $result = app(PricingEngine::class)->price($this->productCostingIn('USD', 10.00));

        $this->assertLessThan($result->listPrice, $result->grossProfit);
        $this->assertGreaterThan(0, $result->grossProfit);
    }

    /**
     * The rule that matters most. An unknown rate must not produce an invented
     * price on a live marketplace.
     */
    public function test_an_unconvertible_currency_stays_native_and_says_so(): void
    {
        config(['services.currency_rates' => ['EUR' => 0.90]]);

        $result = app(PricingEngine::class)->price($this->productCostingIn('XYZ', 10.00));

        $this->assertSame('XYZ', $result->listCurrency, 'No guessed conversion');
        $this->assertNotEmpty(array_filter(
            $result->notes,
            fn ($n) => str_contains($n, 'No published rate')
        ));
    }

    /** The retail currency is configurable rather than hard-coded to euros. */
    public function test_the_retail_currency_can_be_changed(): void
    {
        config(['services.pricing.retail_currency' => 'USD']);

        $result = app(PricingEngine::class)->price($this->productCostingIn('USD', 10.00));

        $this->assertSame('USD', $result->listCurrency);
    }
}
