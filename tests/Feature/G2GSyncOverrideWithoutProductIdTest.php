<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GProductMatcher;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The client's crash: syncing a product to G2G with
 * "SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'product_id'
 * cannot be null" on insert into g2g_products.
 *
 * Root cause: MarketplaceProductOverride can legitimately exist with no
 * g2g_product_id at all -- a search-term-only match, or a price-only override
 * saved from the offer edit screen (G2GOfferController::persistManualPriceOverride).
 * SyncProductToG2GJob::resolveG2GProduct() treated the mere presence of an
 * override row as a pin regardless, and handed back
 * ['product_id' => null, ...] when it had no real id to offer -- which
 * lookupG2GProductId() then wrote straight into g2g_products.product_id
 * (NOT NULL). Fixed by requiring a non-empty g2g_product_id before treating an
 * override as a pin, same as G2A's own resolver already does.
 */
class G2GSyncOverrideWithoutProductIdTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name = 'Eneba 5 EUR'): Product
    {
        $product = Product::create([
            'slug'       => str($name)->slug()->value(),
            'name'       => $name,
            'category'   => 'Gift Card',
            'brand_slug' => 'eneba',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-1',
            'cost_price'      => 3.00,
            'currency'        => 'USD',
            'stock_available' => true,
            'stock_quantity'  => 20,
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

    private function seedConfidentCategory(): void
    {
        G2GCategory::create([
            'category_id'   => 'cat-1',
            'service_id'    => 'svc-1',
            'category_name' => 'Gift Card',
        ]);

        G2GBrand::create([
            'service_id' => 'svc-1',
            'brand_id'   => 'brand-1',
            'brand_name' => 'Eneba',
        ]);
    }

    private function confidentMatcherResult(string $productId, string $name = 'Eneba 5 EUR'): array
    {
        return [
            'product'   => ['product_id' => $productId, 'product_name' => $name],
            'score'     => 1.0,
            'confident' => true,
            'reason'    => 'test fixture: confident match',
            'runner_up' => null,
            'parsed'    => [],
        ];
    }

    public function test_a_price_only_override_does_not_crash_the_sync(): void
    {
        $this->seedConfidentCategory();
        $product = $this->product();

        // The G2G offer-edit screen's own write: a manual price, no match info at
        // all -- this is the shape persistManualPriceOverride() saves.
        MarketplaceProductOverride::create([
            'marketplace'           => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'            => $product->id,
            'manual_price'          => 4.50,
            'manual_price_currency' => 'EUR',
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'eneba-5-eur', 'product_name' => 'Eneba 5 EUR'],
                ]]]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('eneba-5-eur', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-1']]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->once()
                ->andReturn($this->confidentMatcherResult('eneba-5-eur'));
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->sole();

        $this->assertSame('synced', $mapping->status);
        $this->assertSame('eneba-5-eur', $mapping->g2g_product_id);

        $g2gProduct = \App\Models\G2GProduct::where('product_id', 'eneba-5-eur')->first();
        $this->assertNotNull($g2gProduct, 'A real product_id must have been written, not null.');
    }

    public function test_a_search_term_only_override_does_not_crash_the_sync(): void
    {
        $this->seedConfidentCategory();
        $product = $this->product();

        MarketplaceProductOverride::create([
            'marketplace'  => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'   => $product->id,
            'search_term'  => 'Eneba 5 EUR',
            'match_method' => MarketplaceProductOverride::METHOD_SEARCH,
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'eneba-5-eur', 'product_name' => 'Eneba 5 EUR'],
                ]]]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('eneba-5-eur', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-1']]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->once()
                ->andReturn($this->confidentMatcherResult('eneba-5-eur'));
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->sole();
        $this->assertSame('synced', $mapping->status);
        $this->assertSame('eneba-5-eur', $mapping->g2g_product_id);
    }

    /** A real pin (a genuine product_id) still wins outright, unchanged. */
    public function test_a_pinned_override_with_a_real_product_id_still_wins(): void
    {
        $product = $this->product();

        MarketplaceProductOverride::create([
            'marketplace'      => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'       => $product->id,
            'g2g_product_id'   => 'pinned-id',
            'g2g_product_name' => 'Pinned Product',
            'match_method'     => MarketplaceProductOverride::METHOD_PRODUCT_ID,
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('pinned-id', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-1']]);

            $mock->shouldNotReceive('products');
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->sole();
        $this->assertSame('synced', $mapping->status);
        $this->assertSame('pinned-id', $mapping->g2g_product_id);
    }
}
