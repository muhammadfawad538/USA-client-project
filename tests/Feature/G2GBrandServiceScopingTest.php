<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProduct;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GProductMatcher;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * G2G brand ids only mean something within the service they were listed under.
 * resolveBrandAndCategory() used to pick a brand by name across every service at
 * once and pair it with a category resolved from a completely different one --
 * exactly what happened to Amazon.com.tr: the cached "Amazon" brand lived under a
 * different service than the "Gift Cards" category, so G2G was asked for a brand
 * id under a service it does not belong to and answered with zero products.
 *
 * These tests cover the fix: the category is resolved first, and only a brand
 * already known to live under that category's own service is used.
 */
class G2GBrandServiceScopingTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $product = Product::create([
            'slug'          => 'amazon-com-tr-100-try',
            'name'          => 'Amazon.com.tr 100 TRY',
            'category'      => 'Gift Card',
            'store_category' => 'gift_cards',
            'brand_slug'    => 'amazon',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-amazon-tr',
            'cost_price'      => 90.00,
            'currency'        => 'TRY',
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

    /** A category the product's "Gift Cards" store category will confidently match. */
    private function seedCategory(string $serviceId): void
    {
        G2GCategory::create([
            'category_id'   => 'cat-gift-cards',
            'service_id'    => $serviceId,
            'category_name' => 'Gift Cards',
        ]);
    }

    private function confidentMatcherResult(string $productId): array
    {
        return [
            'product'   => ['product_id' => $productId, 'product_name' => 'Amazon TR'],
            'score'     => 1.0,
            'confident' => true,
            'reason'    => 'test fixture: confident match',
            'runner_up' => null,
            'parsed'    => [],
        ];
    }

    /** Brand resolution must use the brand from the same service as the resolved category. */
    public function test_the_in_service_brand_is_used_not_a_same_named_brand_from_elsewhere(): void
    {
        $this->seedCategory('gift-cards-service');

        // The real-world shape: an "Amazon" brand cached under an unrelated
        // service (mirrors Amazon actually being under a different G2G service
        // than Gift Cards), and the correct one under the category's own service.
        G2GBrand::create([
            'service_id' => 'unrelated-service',
            'brand_id'   => 'wrong-amazon',
            'brand_name' => 'Amazon',
        ]);

        G2GBrand::create([
            'service_id' => 'gift-cards-service',
            'brand_id'   => 'right-amazon',
            'brand_name' => 'Amazon',
        ]);

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('gift-cards-service', 'right-amazon', '', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-amazon-tr', 'product_name' => 'Amazon TR'],
                ]]]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('g2g-amazon-tr', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-amazon-tr']]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->once()
                ->andReturn($this->confidentMatcherResult('g2g-amazon-tr'));
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status);
        $this->assertSame('g2g-amazon-tr', $mapping->g2g_product_id);
    }

    /**
     * No brand lives under the resolved category's service: the mismatched,
     * out-of-service brand must not be sent at all, so the fallback correctly
     * searches the category alone rather than pairing category+wrong-service-brand.
     *
     * The matcher is stubbed as *not* confident here so the assertion stays on the
     * request G2G actually received (Mockery's own expectations below, verified at
     * teardown) rather than on the unrelated NOT NULL constraint on
     * g2g_products.brand_id, which a genuinely brandless match would hit -- a
     * pre-existing condition of that table, not something this fix touches.
     */
    public function test_an_out_of_service_brand_is_never_sent_with_the_resolved_category(): void
    {
        $this->seedCategory('gift-cards-service');

        // Only a same-named brand under a different service exists -- the exact
        // situation that used to produce a mismatched service_id+brand_id pair.
        G2GBrand::create([
            'service_id' => 'unrelated-service',
            'brand_id'   => 'wrong-amazon',
            'brand_name' => 'Amazon',
        ]);

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            // The wrong-service brand must never appear in a request, at any tier.
            $mock->shouldNotReceive('products')->with(\Mockery::any(), 'wrong-amazon', \Mockery::any(), \Mockery::any());

            // Falls straight to the category-alone tier: no service, no brand.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-gift-cards', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-amazon-tr', 'product_name' => 'Amazon TR'],
                ]]]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->once()
                ->andReturn([
                    'product'   => null,
                    'score'     => 0.0,
                    'confident' => false,
                    'reason'    => 'test fixture: no confident match',
                    'runner_up' => null,
                    'parsed'    => [],
                ]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        // Queued for review, not synced -- correct given the matcher was told
        // nothing was confident. What this test actually proves is the request
        // shape, enforced by the mock expectations above: the wrong-service brand
        // id was never sent, and the category-alone tier correctly omitted both
        // brand_id and service_id rather than sending them blank.
        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => \App\Models\MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }

    /**
     * Product #1668's actual remaining failure: G2G's /v2/brands enumeration stops
     * at 1,000 brands per service, so a brand past that cap (Amazon, under "Retail
     * Gift Cards") is never cached locally -- $brandId resolves null even though
     * the category and match are otherwise perfectly correct. G2G's /v2/products
     * response carries the matched candidate's own brand_id regardless of that
     * cap, so g2g_products.brand_id -- which is NOT NULL -- must be filled from the
     * candidate itself rather than the capped local cache.
     */
    public function test_the_matched_candidates_own_brand_id_is_used_when_no_brand_is_cached_locally(): void
    {
        $this->seedCategory('gift-cards-service');

        // No G2GBrand row at all under this service -- mirrors Amazon genuinely
        // missing from the cached brand list because it sits past G2G's 1,000
        // brand-per-service enumeration cap, not a naming or scoping mismatch.
        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            // No brand resolved locally, so this falls straight to the category-
            // alone tier, same as the out-of-service-brand test above.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-gift-cards', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-amazon-tr', 'product_name' => 'Amazon TR'],
                ]]]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('g2g-amazon-tr', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-amazon-tr']]);
        });

        // The selected candidate carries its own brand_id straight from G2G, as a
        // real /v2/products response does -- distinct from the (absent) locally
        // cached one, so the test proves the candidate's value wins.
        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->once()
                ->andReturn([
                    'product'   => [
                        'product_id'   => 'g2g-amazon-tr',
                        'product_name' => 'Amazon TR',
                        'brand_id'     => 'lgc_game_25058',
                    ],
                    'score'     => 1.0,
                    'confident' => true,
                    'reason'    => 'test fixture: confident match',
                    'runner_up' => null,
                    'parsed'    => [],
                ]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');

        $g2gProduct = G2GProduct::where('product_id', 'g2g-amazon-tr')->first();
        $this->assertNotNull($g2gProduct);
        $this->assertSame('lgc_game_25058', $g2gProduct->brand_id);
    }
}
