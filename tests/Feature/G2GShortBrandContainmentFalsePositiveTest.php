<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * tryCategoryCandidate()'s local brand lookup matched on bare substring
 * containment with no minimum length, so a one-character G2G brand named
 * "R" was accepted as a match for publisher brand_slug "the fun pimps
 * entertainment llc" purely because "r" sits inside "...entertainment...".
 * That false match set $matchedBrand before the Game Key title fallback's
 * own `if ($matchedBrand === null ...)` guard ever ran, so the correct
 * "7 Days to Die" brand -- cached in the very same service -- was never
 * even looked for. brandDiscoveryMatches()'s localBrandTokenCoverage()
 * check fixes this for both the publisher lookup and the title fallback --
 * "r" shares no token at all with "the fun pimps entertainment llc", so
 * coverage is 0.0, well below the floor.
 */
class G2GShortBrandContainmentFalsePositiveTest extends TestCase
{
    use RefreshDatabase;

    private const SERVICE_ID = 'svc-giftcards';

    private function gameKeyProduct(): Product
    {
        $product = Product::create([
            'slug'           => '7-days-to-die-steam-key-global',
            'name'           => '7 Days to Die Steam Key GLOBAL',
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => 'the fun pimps entertainment llc',
            'platform'       => 'Steam',
            'region_code'    => 'GLOBAL',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'keybin',
            'supplier_sku'    => 'sku-7dtd-1',
            'cost_price'      => 15.00,
            'currency'        => 'USD',
            'stock_available' => true,
            'stock_quantity'  => 10,
            'is_paused'       => false,
        ]);

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
            'status'      => MarketplaceListing::STATUS_LISTED,
        ]);

        return $product;
    }

    private function retailGiftCardsCategory(): G2GCategory
    {
        return G2GCategory::create([
            'category_id'   => 'retail',
            'service_id'    => self::SERVICE_ID,
            'category_name' => 'Retail Gift Cards',
        ]);
    }

    /** @return array{category_id: string, service_id: string, brand_id: ?string, candidates: array, match: ?array, confident: bool} */
    private function tryCandidate(Product $product, G2GCategory $category): array
    {
        $job   = new SyncProductToG2GJob($product);
        $tried = [];

        return (new \ReflectionMethod($job, 'tryCategoryCandidate'))
            ->invokeArgs($job, [app(G2GService::class), $product, $category, &$tried]);
    }

    /**
     * 1 & 2 combined, end to end: "R" must never be selected, the Game Key
     * title fallback must select "7 Days to Die" instead, and the resulting
     * candidate must actually be ACCEPTED once G2G returns a matching
     * product for that brand -- not merely that the right brand_id was
     * picked in isolation.
     */
    public function test_the_title_fallback_selects_seven_days_to_die_not_the_one_letter_brand_r_and_the_candidate_is_accepted(): void
    {
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'lgc_game_19747', 'brand_name' => 'R']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'lgc_game_29006', 'brand_name' => '7 Days to Die']);

        $product  = $this->gameKeyProduct();
        $category = $this->retailGiftCardsCategory();

        $this->mock(G2GService::class, function ($mock) {
            // Proves the wrong brand is never even queried.
            $mock->shouldNotReceive('products')->with(\Mockery::any(), 'lgc_game_19747', \Mockery::any(), \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with(self::SERVICE_ID, 'lgc_game_29006', \Mockery::any(), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-7dtd', 'product_name' => '7 Days to Die'],
                ]]]);
        });

        $result = $this->tryCandidate($product, $category);

        $this->assertSame('lgc_game_29006', $result['brand_id'], 'must resolve via the title fallback, not the one-letter brand "R"');
        $this->assertNotSame('lgc_game_19747', $result['brand_id']);

        // The candidate G2G actually returned for that brand must be
        // accepted as a confident match, not just fetched.
        $this->assertTrue($result['confident'], $result['match']['reason'] ?? 'not confident');
        $this->assertSame('g2g-7dtd', $result['match']['product']['product_id'] ?? null);
    }

    /** 3: a genuine, longer publisher-brand match must still win exactly as before. */
    public function test_a_real_longer_publisher_brand_match_still_wins(): void
    {
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'brand-hello-games', 'brand_name' => 'Hello Games']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'brand-no-mans-sky', 'brand_name' => "No Man's Sky"]);

        $product = Product::create([
            'slug'           => 'no-mans-sky-steam-key-global',
            'name'           => "No Man's Sky Steam Key GLOBAL",
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => 'hello games',
            'platform'       => 'Steam',
            'region_code'    => 'GLOBAL',
        ]);
        $category = $this->retailGiftCardsCategory();

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')->with(\Mockery::any(), 'brand-no-mans-sky', \Mockery::any(), \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with(self::SERVICE_ID, 'brand-hello-games', \Mockery::any(), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-hello-games', 'product_name' => 'Hello Games'],
                ]]]);
        });

        $result = $this->tryCandidate($product, $category);

        $this->assertSame('brand-hello-games', $result['brand_id'], 'a genuine publisher match must still be used, not skipped');
        $this->assertTrue($result['confident'], $result['match']['reason'] ?? 'not confident');
    }
}
