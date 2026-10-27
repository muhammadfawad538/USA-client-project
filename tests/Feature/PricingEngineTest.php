<?php

namespace Tests\Feature;

use App\Models\MarkupRule;
use App\Models\Product;
use App\Models\Settings;
use App\Services\Pricing\PricingEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pricing — plan Phase 2a Step 8, and the tier model the client specified.
 *
 * The tiers used here mirror the live configuration: 0-10% discount to 20% markup,
 * 11-20% to 25%, 21%+ to 30%, plus a negative tier for products that cost more than
 * they are worth.
 */
class PricingEngineTest extends TestCase
{
    use RefreshDatabase;

    private PricingEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = app(PricingEngine::class);

        MarkupRule::insert([
            ['label' => 'Negative',     'min_discount' => -100, 'max_discount' => 0,   'markup_percentage' => 20, 'is_active' => true],
            ['label' => 'Baseline',     'min_discount' => 0,    'max_discount' => 10,  'markup_percentage' => 20, 'is_active' => true],
            ['label' => 'Accelerated',  'min_discount' => 11,   'max_discount' => 20,  'markup_percentage' => 25, 'is_active' => true],
            ['label' => 'Max Leverage', 'min_discount' => 21.01,'max_discount' => 100, 'markup_percentage' => 30, 'is_active' => true],
        ]);

        $this->setting('pricing_negative_tier_policy', 'review');
        $this->setting('pricing_commission_rate_g2g', '0');
        $this->setting('pricing_margin_floor_amount', '0');
        $this->setting('pricing_margin_floor_percent', '0');
    }

    private function setting(string $key, string $value): void
    {
        Settings::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /** Face value 100 with a given cost produces a known discount percentage. */
    private function product(float $cost, ?float $faceValue = 100.0, bool $edited = false, ?float $retail = null): Product
    {
        return new Product([
            'slug'              => 'test-product',
            'name'              => 'Test Product',
            'price_incl_vat'    => $cost,
            'price_currency'    => 'eur',
            'face_value_amount' => $faceValue,
            'is_edited'         => $edited,
            'retail_value'      => $retail,
        ]);
    }

    // ------------------------------------------------- the client's tiers

    public function test_a_small_discount_uses_the_baseline_tier(): void
    {
        // cost 95 against face 100 = 5% discount → Baseline, 20% markup
        $result = $this->engine->price($this->product(95.0));

        $this->assertSame('Baseline', $result->tierLabel());
        $this->assertSame(20.0, $result->markupPercent);
        $this->assertSame(114.0, $result->listPrice);
    }

    public function test_a_mid_discount_uses_the_accelerated_tier(): void
    {
        // cost 85 against face 100 = 15% discount → Accelerated, 25%
        $result = $this->engine->price($this->product(85.0));

        $this->assertSame('Accelerated', $result->tierLabel());
        $this->assertSame(106.25, $result->listPrice);
    }

    public function test_a_deep_discount_uses_the_max_tier(): void
    {
        // cost 50 against face 100 = 50% discount → Max Leverage, 30%
        $result = $this->engine->price($this->product(50.0));

        $this->assertSame('Max Leverage', $result->tierLabel());
        $this->assertSame(65.0, $result->listPrice);
    }

    // -------------------------------------------------------- the gaps

    /**
     * The stored ranges are 0-10, 11-20, 21.01-100, so a 10.5% discount sat in a
     * hole and silently took a hardcoded default. It should land in Baseline.
     */
    public function test_a_discount_between_tiers_no_longer_falls_through(): void
    {
        // cost 89.50 against face 100 = 10.5% discount
        $result = $this->engine->price($this->product(89.50));

        $this->assertNotNull($result->tier, 'A discount between tiers must still match a rule');
        $this->assertSame('Baseline', $result->tierLabel());
    }

    public function test_the_second_gap_also_resolves(): void
    {
        // cost 79.50 against face 100 = 20.5% discount, between Accelerated and Max
        $result = $this->engine->price($this->product(79.50));

        $this->assertSame('Accelerated', $result->tierLabel());
    }

    // --------------------------------------------------- the negative tier

    /**
     * The client's example: face value 20, supplier charges 22.
     */
    public function test_a_product_costing_more_than_face_value_is_negative_tier(): void
    {
        $result = $this->engine->price($this->product(22.0, 20.0));

        $this->assertTrue($result->isNegativeTier);
        $this->assertSame('Negative', $result->tierLabel());
        $this->assertEqualsWithDelta(-10.0, $result->discountPercent, 0.01);
    }

    /** Negative tier follows the first rule's markup, as the client specified. */
    public function test_the_negative_tier_uses_the_first_rule_markup(): void
    {
        $baseline = MarkupRule::where('label', 'Baseline')->first();
        $negative = $this->engine->resolveTier(-10.0);

        $this->assertSame(
            (float) $baseline->markup_percentage,
            (float) $negative->markup_percentage
        );
    }

    /**
     * It is now a real rule, so editing it takes effect — previously this value was
     * hardcoded and would have silently ignored the change.
     */
    public function test_the_negative_tier_is_editable(): void
    {
        MarkupRule::where('label', 'Negative')->update(['markup_percentage' => 35]);

        $result = $this->engine->price($this->product(22.0, 20.0));

        $this->assertSame(35.0, $result->markupPercent);
    }

    /** Default policy holds these back rather than listing them automatically. */
    public function test_negative_tier_products_are_held_for_review_by_default(): void
    {
        $result = $this->engine->price($this->product(22.0, 20.0));

        $this->assertFalse($result->shouldList);
        $this->assertNotEmpty($result->notes);
    }

    public function test_negative_tier_products_can_be_listed_when_the_owner_chooses(): void
    {
        $this->setting('pricing_negative_tier_policy', 'list');

        $result = $this->engine->price($this->product(22.0, 20.0));

        $this->assertTrue($result->shouldList);
        $this->assertTrue($result->isNegativeTier, 'Still flagged, just not blocked');
    }

    // ------------------------------------------------------- commission

    /** With no commission configured, gross and net agree. */
    public function test_without_a_commission_rate_net_equals_gross(): void
    {
        $result = $this->engine->price($this->product(50.0));

        $this->assertSame($result->grossProfit, $result->netProfit);
    }

    /**
     * The substantive improvement: a 30% markup is not 30% profit once the
     * marketplace takes its cut.
     */
    public function test_commission_is_deducted_from_reported_profit(): void
    {
        $this->setting('pricing_commission_rate_g2g', '10');

        // cost 50, 30% markup → list 65. Commission 10% of 65 = 6.50.
        $result = $this->engine->price($this->product(50.0));

        $this->assertSame(65.0, $result->listPrice);
        $this->assertSame(15.0, $result->grossProfit);
        $this->assertSame(6.5, $result->commissionAmount);
        $this->assertSame(8.5, $result->netProfit, 'Profit must be net of commission');
    }

    /** A sale that loses money after fees must not be listed silently. */
    public function test_a_sale_that_loses_money_after_commission_is_held_back(): void
    {
        $this->setting('pricing_commission_rate_g2g', '30');

        // cost 95, 20% markup → 114. Commission 30% of 114 = 34.20. Net = -15.20.
        $result = $this->engine->price($this->product(95.0));

        $this->assertLessThan(0, $result->netProfit);
        $this->assertFalse($result->shouldList);
        $this->assertFalse($result->isProfitable());
    }

    // ----------------------------------------------------- margin floor

    public function test_a_minimum_profit_floor_raises_the_price(): void
    {
        $this->setting('pricing_margin_floor_amount', '20');

        // cost 95, tier gives 114 (profit 19) — below the 20 floor, so it lifts.
        $result = $this->engine->price($this->product(95.0));

        $this->assertTrue($result->floorApplied);
        $this->assertGreaterThanOrEqual(20.0, $result->netProfit);
    }

    /** The floor is a minimum, never a cap. */
    public function test_the_floor_does_not_lower_a_healthy_price(): void
    {
        $this->setting('pricing_margin_floor_amount', '1');

        $result = $this->engine->price($this->product(50.0));

        $this->assertFalse($result->floorApplied);
        $this->assertSame(65.0, $result->listPrice);
    }

    public function test_a_percentage_floor_is_honoured_after_commission(): void
    {
        $this->setting('pricing_commission_rate_g2g', '10');
        $this->setting('pricing_margin_floor_percent', '25');

        $result = $this->engine->price($this->product(50.0));

        $this->assertTrue($result->floorApplied);
        $this->assertGreaterThanOrEqual(24.99, $result->netMarginPercent);
    }

    // ------------------------------------------- per-supplier / per-market

    public function test_a_supplier_specific_rule_beats_the_general_one(): void
    {
        MarkupRule::create([
            'label' => 'Zendit deep', 'min_discount' => 21.01, 'max_discount' => 100,
            'markup_percentage' => 45, 'supplier_key' => 'zendit', 'is_active' => true,
        ]);

        $general = $this->engine->price($this->product(50.0));
        $zendit  = $this->engine->price($this->product(50.0), ['supplier_key' => 'zendit']);

        $this->assertSame(30.0, $general->markupPercent);
        $this->assertSame(45.0, $zendit->markupPercent);
    }

    public function test_marketplaces_can_price_independently(): void
    {
        MarkupRule::create([
            'label' => 'G2A deep', 'min_discount' => 21.01, 'max_discount' => 100,
            'markup_percentage' => 40, 'marketplace' => 'g2a', 'is_active' => true,
        ]);

        $g2g = $this->engine->price($this->product(50.0), ['marketplace' => 'g2g']);
        $g2a = $this->engine->price($this->product(50.0), ['marketplace' => 'g2a']);

        $this->assertSame(30.0, $g2g->markupPercent);
        $this->assertSame(40.0, $g2a->markupPercent);
    }

    public function test_an_inactive_rule_is_ignored(): void
    {
        MarkupRule::where('label', 'Max Leverage')->update(['is_active' => false]);

        $result = $this->engine->price($this->product(50.0));

        $this->assertSame('Accelerated', $result->tierLabel());
    }

    // -------------------------------------------------- manual overrides

    public function test_a_manual_price_overrides_the_tiers(): void
    {
        $result = $this->engine->price($this->product(50.0, 100.0, edited: true, retail: 80.0));

        $this->assertSame(80.0, $result->listPrice);
        $this->assertNull($result->tier);
        $this->assertTrue($result->shouldList);
    }

    /** A deliberate manual price is respected even if it looks unprofitable. */
    public function test_an_unprofitable_manual_price_is_flagged_but_allowed(): void
    {
        $result = $this->engine->price($this->product(50.0, 100.0, edited: true, retail: 40.0));

        $this->assertTrue($result->shouldList);
        $this->assertFalse($result->isProfitable());
        $this->assertNotEmpty($result->notes);
    }

    // ------------------------------------- marketplace-scoped manual price

    /**
     * The client's own ask: a manual price for this product on G2A must never
     * change what it sells for on G2G -- the global is_edited/retail_value
     * override above has no marketplace of its own at all, which is exactly
     * what MarketplaceProductOverride's own marketplace column fixes.
     */
    public function test_a_marketplace_scoped_manual_price_only_applies_to_that_marketplace(): void
    {
        $product = Product::create([
            'slug'              => 'scoped-product',
            'name'              => 'Scoped Product',
            'price_incl_vat'    => 95.0,
            'price_currency'    => 'eur',
            'face_value_amount' => 100.0,
        ]);

        \App\Models\MarketplaceProductOverride::create([
            'marketplace'           => 'g2a',
            'product_id'            => $product->id,
            'manual_price'          => 33.00,
            'manual_price_currency' => 'EUR',
        ]);

        $g2a = $this->engine->price($product, ['marketplace' => 'g2a']);
        $g2g = $this->engine->price($product, ['marketplace' => 'g2g']);

        $this->assertSame(33.00, $g2a->listPrice);
        $this->assertNull($g2a->tier, 'The manual override bypasses markup tiers');

        $this->assertNotSame(33.00, $g2g->listPrice, 'G2G must price normally, unaffected by the G2A-only override');
        $this->assertSame('Baseline', $g2g->tierLabel());
    }

    /** The marketplace-scoped override wins even when the global one is also set. */
    public function test_the_marketplace_scoped_override_beats_the_global_one(): void
    {
        $product = Product::create([
            'slug'              => 'scoped-product-2',
            'name'              => 'Scoped Product 2',
            'price_incl_vat'    => 50.0,
            'price_currency'    => 'eur',
            'face_value_amount' => 100.0,
            'is_edited'         => true,
            'retail_value'      => 999.00,
        ]);

        \App\Models\MarketplaceProductOverride::create([
            'marketplace'           => 'g2g',
            'product_id'            => $product->id,
            'manual_price'          => 42.00,
            'manual_price_currency' => 'EUR',
        ]);

        $result = $this->engine->price($product, ['marketplace' => 'g2g']);

        $this->assertSame(42.00, $result->listPrice);
    }

    /** No override for this marketplace means normal tiered pricing, as before. */
    public function test_no_marketplace_override_falls_through_to_normal_pricing(): void
    {
        $product = Product::create([
            'slug'              => 'scoped-product-3',
            'name'              => 'Scoped Product 3',
            'price_incl_vat'    => 95.0,
            'price_currency'    => 'eur',
            'face_value_amount' => 100.0,
        ]);

        $result = $this->engine->price($product, ['marketplace' => 'g2a']);

        $this->assertSame('Baseline', $result->tierLabel());
    }

    // ------------------------------------------- cross-currency face values

    /** A product whose face value and cost share a currency compares directly. */
    private function crossCurrencyProduct(float $face, string $faceCcy, float $cost, string $costCcy): Product
    {
        return new Product([
            'slug'                => 'cross-ccy',
            'name'                => 'Cross Currency Product',
            'face_value_amount'   => $face,
            'face_value_currency' => $faceCcy,
            'price_incl_vat'      => $cost,
            'price_currency'      => $costCcy,
        ]);
    }

    /**
     * The live bug this caught: a 500 CZK card costing 21.34 EUR was read as a
     * 95.7% discount, landing it in the deepest markup tier and listing a product
     * worth about 20 EUR at nearly 28. Roughly a fifth of the catalog is priced
     * across currencies like this.
     */
    public function test_a_cross_currency_face_value_is_not_compared_raw(): void
    {
        $result = $this->engine->price($this->crossCurrencyProduct(500, 'CZK', 21.34, 'EUR'));

        $this->assertNotEqualsWithDelta(
            95.7,
            $result->discountPercent,
            1.0,
            'Comparing 500 CZK against 21.34 EUR directly is meaningless'
        );
    }

    /** Without a rate the discount is unknowable, so the product is not listed. */
    public function test_an_unconvertible_pair_is_held_rather_than_guessed(): void
    {
        $this->setting('pricing_negative_tier_policy', 'list');
        config(['services.currency_rates' => []]);

        $result = $this->engine->price($this->crossCurrencyProduct(500, 'CZK', 21.34, 'EUR'));

        $this->assertFalse($result->shouldList);
        $this->assertStringContainsString('no exchange rate is configured', implode(' ', $result->notes));
    }

    /** With rates configured, the comparison becomes real and the tier is correct. */
    public function test_a_configured_rate_produces_the_right_tier(): void
    {
        // 25 CZK = 1 USD, 1 EUR = 1 USD. So 500 CZK = 20 USD, cost 21.34 EUR = 21.34 USD.
        // Cost exceeds face value, so this is genuinely a negative-tier product.
        config(['services.currency_rates' => ['CZK' => 25.0, 'EUR' => 1.0]]);

        $result = $this->engine->price($this->crossCurrencyProduct(500, 'CZK', 21.34, 'EUR'));

        $this->assertTrue($result->isNegativeTier, 'A 20 USD card costing 21.34 USD is an overpay');
        $this->assertSame('Negative', $result->tierLabel());
        $this->assertLessThan(0, $result->discountPercent);
    }

    /** Same currency on both sides needs no conversion and stays reliable. */
    public function test_matching_currencies_are_unaffected(): void
    {
        $result = $this->engine->price($this->crossCurrencyProduct(100, 'EUR', 50, 'EUR'));

        $this->assertSame('Max Leverage', $result->tierLabel());
        $this->assertTrue($result->shouldList);
    }

    /** An unlabelled currency is treated as same-currency rather than blocking. */
    public function test_missing_currency_labels_do_not_block_pricing(): void
    {
        $product = new Product([
            'slug' => 'no-ccy', 'name' => 'No Currency',
            'face_value_amount' => 100, 'price_incl_vat' => 50,
        ]);

        $result = $this->engine->price($product);

        $this->assertTrue($result->shouldList);
        $this->assertSame('Max Leverage', $result->tierLabel());
    }

    // ------------------------------------------------------- edge cases

    public function test_a_product_without_a_face_value_still_prices(): void
    {
        $result = $this->engine->price($this->product(50.0, null));

        $this->assertSame(0.0, $result->discountPercent);
        $this->assertSame('Baseline', $result->tierLabel());
        $this->assertSame(60.0, $result->listPrice);
    }

    public function test_pricing_explains_itself(): void
    {
        $this->setting('pricing_commission_rate_g2g', '10');

        $array = $this->engine->price($this->product(50.0))->toArray();

        $this->assertSame(65.0, $array['list_price']);
        $this->assertSame('Max Leverage', $array['tier']);
        $this->assertSame(8.5, $array['net_profit']);
        $this->assertArrayHasKey('net_margin_percent', $array);
    }
}
