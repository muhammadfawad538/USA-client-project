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
 * A brand entirely absent from local G2G catalogue data -- Roblox is the
 * concrete example, confirmed in this session's own investigation to have
 * zero matching rows in g2g_brands at all -- cannot be reached by the
 * automatic matcher: resolveBrandAndCategory() only ever reads G2GBrand and
 * G2GCategory, never calls G2G live to discover a brand it doesn't already
 * know about.
 *
 * Investigation found this is already handled by existing infrastructure,
 * not a gap needing new code: MarketplaceProductOverride's g2g_product_id is
 * never validated against a local G2GProduct row (MatchReviewController::store()
 * only checks the format, never existence), and SyncProductToG2GJob reads the
 * override *before* ever calling resolveBrandAndCategory() -- once a
 * g2g_product_id is set, $g2gProductId is truthy and the whole brand/category
 * resolution branch is skipped entirely (see handle(), the `if (! $g2gProductId)`
 * guard). persistLocalOffer() also already falls back to empty strings for a
 * service/brand id it cannot find locally, rather than requiring one.
 *
 * These tests lock in that this already works end-to-end, since nothing
 * previously exercised the full sync with a truly unknown brand -- only the
 * override's own storage was tested, not what SyncProductToG2GJob does with it.
 */
class G2GMissingBrandManualMappingTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $product = Product::create([
            'slug'       => 'roblox-800-robux',
            'name'       => 'Roblox 800 Robux',
            'brand_slug' => 'roblox',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-roblox-800',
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
     * The core case: no G2GBrand, no G2GCategory match, and no G2GProduct row
     * anywhere for this brand -- an admin who found the product by browsing
     * G2G's own site directly pastes its id in by hand.
     */
    public function test_a_manual_override_syncs_successfully_when_the_brand_is_entirely_unknown_locally(): void
    {
        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        MarketplaceProductOverride::create([
            'marketplace'      => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'       => $product->id,
            'g2g_product_id'   => 'roblox-800-robux-global',
            'g2g_product_name' => 'Roblox 800 Robux (Global)',
            'match_method'     => MarketplaceProductOverride::METHOD_PRODUCT_ID,
        ]);

        $g2g = $this->mock(G2GService::class, function ($mock) {
            // brands()/products() are never stubbed here -- if resolveBrandAndCategory()
            // were still called despite the override, either call would throw
            // "no matching handler found" and fail this test.
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('roblox-800-robux-global', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-roblox-800']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status);
        $this->assertSame('roblox-800-robux-global', $mapping->g2g_product_id);
    }

    /** The override must also clear any pending review, same as an ordinary (locally-known) mapping does. */
    public function test_it_clears_a_pending_review_for_the_same_unmatched_brand(): void
    {
        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        MarketplaceMatchReview::create([
            'marketplace'     => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'      => $product->id,
            'product_name'    => $product->name,
            'parsed_brand'    => 'roblox',
            'candidate_count' => 0,
            'reason'          => 'No G2G category candidate scored confidently for "roblox".',
            'status'          => MarketplaceMatchReview::STATUS_PENDING,
        ]);

        MarketplaceProductOverride::create([
            'marketplace'      => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'       => $product->id,
            'g2g_product_id'   => 'roblox-800-robux-global',
            'g2g_product_name' => 'Roblox 800 Robux (Global)',
            'match_method'     => MarketplaceProductOverride::METHOD_PRODUCT_ID,
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-roblox-800']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => MarketplaceMatchReview::STATUS_RESOLVED,
        ]);
    }

    /**
     * The admin API itself: MatchReviewController::store() must accept a
     * g2g_product_id with no corresponding local G2GProduct row -- confirmed
     * by reading the controller, this was never checked for existence, only
     * for format. Locked in here explicitly rather than left implicit.
     */
    public function test_the_override_endpoint_accepts_a_product_id_with_no_local_g2gproduct_row(): void
    {
        $admin = \App\Models\User::create([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => bcrypt('secret'),
        ]);
        $admin->forceFill(['role' => 'admin'])->save();

        $product = $this->product();

        $this->assertDatabaseMissing('g2g_products', ['product_id' => 'roblox-800-robux-global']);

        $this->actingAs($admin)
            ->postJson('/'.config('admin.prefix').'/match-reviews/override', [
                'product_id'     => $product->id,
                'g2g_product_id' => 'roblox-800-robux-global',
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('marketplace_product_overrides', [
            'product_id'     => $product->id,
            'g2g_product_id' => 'roblox-800-robux-global',
        ]);
    }
}
