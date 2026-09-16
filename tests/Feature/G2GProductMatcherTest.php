<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Catalog\StoreCategory;
use App\Services\G2GProductMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers the plan's Phase 2a Step 1: products must match correctly and consistently
 * across title, region, platform and key type.
 *
 * The names used here are taken from the production database, not invented, so the
 * cases reflect what the catalogs actually contain.
 */
class G2GProductMatcherTest extends TestCase
{
    use RefreshDatabase;

    private G2GProductMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new G2GProductMatcher();
    }

    private function product(string $name, ?string $brandSlug = null, ?string $currency = null, $faceValue = null, ?string $storeCategory = null): Product
    {
        return new Product([
            'name'                => $name,
            'brand_slug'          => $brandSlug,
            'face_value_currency' => $currency,
            'face_value_amount'   => $faceValue,
            'store_category'      => $storeCategory,
        ]);
    }

    private function candidate(string $name, string $id): array
    {
        return ['product_id' => $id, 'product_name' => $name];
    }

    // ---------------------------------------------------------------- parsing

    public function test_parses_local_name_into_brand_denomination_currency_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('paypal 15 GBP WW', 'paypal'));

        $this->assertSame('paypal', $parsed['brand']);
        $this->assertSame('GBP', $parsed['currency']);
        $this->assertSame('GLOBAL', $parsed['region']);
    }

    public function test_parses_g2g_taxonomy_name(): void
    {
        $parsed = $this->matcher->parseG2GProductName('Gift Cards > Amazon > UK');

        $this->assertSame('amazon', $parsed['brand']);
        $this->assertSame('GB', $parsed['region'], 'UK must fold to the ISO code GB');
    }

    /**
     * The trailing token of a local name is not always a region — it is often a
     * currency. Treating "EUR" as a region would reject every valid candidate.
     */
    public function test_trailing_currency_is_not_mistaken_for_a_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Rewarble Luxon Pay Variable EUR', 'rewarble-luxon-pay'));

        $this->assertSame('EUR', $parsed['currency']);
        $this->assertNull($parsed['region'], 'EUR is a currency, not a region');
    }

    public function test_ww_and_global_normalize_to_the_same_region(): void
    {
        $this->assertSame(
            $this->matcher->normalizeRegion('WW'),
            $this->matcher->normalizeRegion('Global')
        );
    }

    public function test_brand_normalization_strips_punctuation_and_noise_words(): void
    {
        $this->assertSame('rewarble dana', $this->matcher->normalizeBrand('Rewarble-DANA'));
        $this->assertSame('rewarble dana', $this->matcher->normalizeBrand('Rewarble DANA Gift Card'));
        $this->assertSame('amazon', $this->matcher->normalizeBrand('Amazon Gift Cards'));
    }

    // ---------------------------------------------------------------- matching

    public function test_matches_brand_and_region(): void
    {
        $result = $this->matcher->match(
            $this->product('amazon 50 GBP UK', 'amazon'),
            [
                $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
                $this->candidate('Gift Cards > Amazon > UK', 'amazon-uk'),
            ]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('amazon-uk', $result['product']['product_id']);
    }

    /**
     * The failure that motivated this work: a buyer paying for one region must never
     * be handed another region's code.
     */
    public function test_wrong_region_candidate_is_rejected_outright(): void
    {
        $result = $this->matcher->match(
            $this->product('amazon 50 AUD AU', 'amazon'),
            [$this->candidate('Gift Cards > Amazon > UK', 'amazon-uk')]
        );

        $this->assertNull($result['product'], 'A UK product must never satisfy an AU order');
    }

    public function test_exact_region_is_preferred_over_global(): void
    {
        $result = $this->matcher->match(
            $this->product('amazon 50 GBP UK', 'amazon'),
            [
                $this->candidate('Gift Cards > Amazon > Global', 'amazon-global'),
                $this->candidate('Gift Cards > Amazon > UK', 'amazon-uk'),
            ]
        );

        $this->assertSame('amazon-uk', $result['product']['product_id']);
    }

    public function test_global_candidate_satisfies_a_regional_request(): void
    {
        $result = $this->matcher->match(
            $this->product('eneba 20 EUR DE', 'eneba'),
            [$this->candidate('Gift Cards > Eneba > Global', 'eneba-global')]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('eneba-global', $result['product']['product_id']);
    }

    // ------------------------------------------------- the old failure modes

    /**
     * The old matcher ended with `return $g2gProductList[0]`, so an unrelated
     * product was returned as a confident match whenever nothing matched.
     */
    public function test_unrelated_catalog_never_yields_a_match(): void
    {
        $result = $this->matcher->match(
            $this->product('paypal 5 AUD WW', 'paypal'),
            [
                $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
                $this->candidate('Gift Cards > Airbnb > NL', 'airbnb-nl'),
                $this->candidate('Gift Cards > Twitch > UK', 'twitch-uk'),
            ]
        );

        $this->assertNull($result['product'], 'No candidate is a paypal product');
        $this->assertStringContainsString('No candidate matched', $result['reason']);
    }

    /**
     * The old matcher took the first word and substring-matched it, so "Free Fire"
     * would latch onto any product name containing "free".
     */
    public function test_single_shared_word_is_not_enough_to_match(): void
    {
        $result = $this->matcher->match(
            $this->product('Free Fire 210 + 21 Diamonds', 'free-fire'),
            [$this->candidate('Gift Cards > Freenow Travel Credit > DE', 'freenow-de')]
        );

        $this->assertNull($result['product']);
    }

    /** Two equally plausible candidates are a coin flip; a human decides instead. */
    public function test_ambiguous_candidates_are_sent_for_review(): void
    {
        $result = $this->matcher->match(
            $this->product('razer 40 PLN EU', 'razer'),
            [
                $this->candidate('Gift Cards > Razer > Global', 'razer-a'),
                $this->candidate('Gift Cards > Razer Gift Card > Global', 'razer-b'),
            ]
        );

        $this->assertNull($result['product']);
        $this->assertStringContainsString('Ambiguous', $result['reason']);
    }

    /**
     * "Items > Free Fire" vs "Accounts > Free Fire" used to tie exactly, since the
     * taxonomy prefix was discarded before scoring. The product's own storefront
     * classification (store_category, set by StoreCategory::classify()/catalog:classify)
     * is now the tie-breaker: a product already known to credit a wallet is never an
     * account sale.
     */
    public function test_a_wallet_top_up_prefers_the_items_taxonomy_over_accounts(): void
    {
        $result = $this->matcher->match(
            $this->product('Free Fire Diamonds VE', 'free-fire', null, null, StoreCategory::GAMING_GIFT_CARDS),
            [
                $this->candidate('Items > Free Fire > Venezuela', 'ff-items'),
                $this->candidate('Accounts > Free Fire > Venezuela', 'ff-accounts'),
            ]
        );

        $this->assertSame('ff-items', $result['product']['product_id']);
        $this->assertTrue($result['confident']);
    }

    /** A product with no wallet-top-up classification is untouched by the tie-breaker. */
    public function test_a_non_top_up_product_still_reports_a_genuine_tie(): void
    {
        $result = $this->matcher->match(
            $this->product('razer 40 PLN EU', 'razer'),
            [
                $this->candidate('Items > Razer > Global', 'razer-items'),
                $this->candidate('Accounts > Razer > Global', 'razer-accounts'),
            ]
        );

        $this->assertNull($result['product']);
        $this->assertStringContainsString('Ambiguous', $result['reason']);
    }

    public function test_empty_candidate_list_is_reported_not_guessed(): void
    {
        $result = $this->matcher->match($this->product('paypal 5 AUD WW', 'paypal'), []);

        $this->assertNull($result['product']);
        $this->assertSame(0.0, $result['score']);
    }

    // ---------------------------------------------------------------- platform

    public function test_conflicting_platforms_are_not_matched(): void
    {
        $result = $this->matcher->match(
            $this->product('Apex Legends Coin PlayStation 1000', 'apex-legends'),
            [$this->candidate('Gift Cards > Apex Legends Coin Xbox > Global', 'apex-xbox')]
        );

        $this->assertFalse($result['confident'], 'Xbox must not satisfy a PlayStation order');
    }

    public function test_platform_aliases_fold_together(): void
    {
        $this->assertSame('XBOX', $this->matcher->detectPlatform('Apex Legends Coin Xbox One'));
        $this->assertSame('XBOX', $this->matcher->detectPlatform('Apex Coin XB1'));
        $this->assertSame('PSN', $this->matcher->detectPlatform('PlayStation Network Card'));
    }

    /** Multi-word brands must survive hyphenation differences between catalogs. */
    public function test_multiword_hyphenated_brand_matches(): void
    {
        $result = $this->matcher->match(
            $this->product('rewarble-discord 50 USD WW', 'rewarble-discord'),
            [
                $this->candidate('Gift Cards > Rewarble Discord > Global', 'rw-discord'),
                $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
            ]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('rw-discord', $result['product']['product_id']);
    }
}
