<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceMatchReview;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An operator's manual mapping must survive an unrelated attribute refusal.
 *
 * The defect: handle()'s catch (AttributeUnresolvedException $e) block called
 * queueAttributeReview() unconditionally, which always set MarketplaceMatchReview
 * back to STATUS_PENDING -- even when a MarketplaceProductOverride already existed
 * and the review had already been resolved by hand. An operator's correct product
 * pick was undone on every sync purely because some other, unrelated attribute
 * group (an edition/platform picker with no numeric or brand signal to score) could
 * not be auto-resolved, and the product silently reappeared in Manual Mapping
 * looking unresolved despite the mapping underneath it being correct and untouched.
 */
class AttributeReviewOverridePreservationTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $product = Product::create([
            'slug'       => 'testbrand-key-global',
            'name'       => 'TestBrand Key GLOBAL',
            'brand_slug' => 'testbrand',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-testbrand-key',
            'cost_price'      => 8.00,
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

    /**
     * An attribute group no heuristic or lock can decide -- options that share no
     * number, currency, or brand token with the product at all.
     */
    private function unresolvableAttributeGroupResponse(): array
    {
        return [
            'payload' => [
                'attribute_group_list' => [[
                    'attribute_group_id'   => 'edition-grp',
                    'attribute_group_name' => 'Edition',
                    'is_required'          => 1,
                    'attribute_list'       => [
                        ['attribute_id' => 'edition-a', 'attribute_name' => 'Standard Bundle'],
                        ['attribute_id' => 'edition-b', 'attribute_name' => 'Deluxe Bundle'],
                    ],
                ]],
            ],
        ];
    }

    // --------------------------------------------------------- (A) override exists

    public function test_an_override_keeps_the_review_resolved_when_an_unrelated_attribute_cannot_be_decided(): void
    {
        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        MarketplaceProductOverride::create([
            'marketplace'      => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'       => $product->id,
            'g2g_product_id'   => 'testbrand-key-global',
            'g2g_product_name' => 'TestBrand Key (Global)',
            'match_method'     => MarketplaceProductOverride::METHOD_PRODUCT_ID,
        ]);

        MarketplaceMatchReview::create([
            'marketplace'  => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'   => $product->id,
            'product_name' => $product->name,
            'status'       => MarketplaceMatchReview::STATUS_RESOLVED,
        ]);

        $this->mock(G2GService::class, function ($mock) {
            // upsertOffer is deliberately never stubbed: buildAndStoreOfferAttributes()
            // must throw before it would ever be reached, so a call to it here would
            // itself fail the test with Mockery's "no matching handler found".
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('testbrand-key-global', \Mockery::any())
                ->andReturn($this->unresolvableAttributeGroupResponse());
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $this->assertSame(
            MarketplaceMatchReview::STATUS_RESOLVED,
            MarketplaceMatchReview::where('product_id', $product->id)->sole()->status,
            'An operator-resolved mapping must not be reopened by an unrelated attribute refusal'
        );

        $this->assertDatabaseCount('marketplace_match_reviews', 1);

        // (C) the override itself must be untouched.
        $override = MarketplaceProductOverride::where('product_id', $product->id)->sole();
        $this->assertSame('testbrand-key-global', $override->g2g_product_id);

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('needs_review', $mapping->status, 'The mapping itself still records the attribute problem');
    }

    // ------------------------------------------------------- (B) no override

    public function test_the_review_still_reopens_when_no_override_exists(): void
    {
        $product = $this->product();

        // A cached mapping id, standing in for a normal prior automatic match --
        // this reaches the same pushG2GOffer() -> buildAndStoreOfferAttributes()
        // path without needing to mock brand/category resolution.
        G2GProductMapping::create([
            'product_id'     => $product->id,
            'g2g_product_id' => 'testbrand-key-global',
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('testbrand-key-global', \Mockery::any())
                ->andReturn($this->unresolvableAttributeGroupResponse());
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $review = MarketplaceMatchReview::where('product_id', $product->id)->sole();

        $this->assertSame(
            MarketplaceMatchReview::STATUS_PENDING,
            $review->status,
            'Existing behaviour must be preserved: with no override, an unresolved attribute still queues the review'
        );

        // (C) still no override, and nothing created one as a side effect.
        $this->assertSame(0, MarketplaceProductOverride::where('product_id', $product->id)->count());
    }
}
