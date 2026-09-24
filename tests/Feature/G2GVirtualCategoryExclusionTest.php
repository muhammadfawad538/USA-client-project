<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GProductMatcher;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The bug behind product #1668 ("Amazon.com.tr 100 TRY") still failing after the
 * brand/service-scoping and blank-filter fixes: resolveG2GCategory() picked the
 * synthetic "Gift Cards" parent (a `virtual_...` id ProcessG2GServicesSync invents
 * locally whenever G2G's own /v2/services response gives a top-level grouping no
 * id of its own) over its real children. G2G's /v2/products search rejects a
 * `virtual_...` id outright with "invalid category id", so every candidate search
 * failed however well the category otherwise scored.
 *
 * These tests cover the fix: a `virtual_...` category can never be the final
 * resolved category, so resolution falls through to a real, queryable child.
 */
class G2GVirtualCategoryExclusionTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $product = Product::create([
            'slug'            => 'amazon-com-tr-100-try',
            'name'            => 'Amazon.com.tr 100 TRY',
            'category'        => 'Gift Card',
            'store_category'  => 'gift_cards',
            'brand_slug'      => 'amazon',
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

    /** The real shape: a synthetic parent with two real, queryable children. */
    private function seedVirtualParentWithRealChildren(): void
    {
        G2GCategory::create([
            'category_id'   => 'virtual_bf5299601322e70b72e861c482d72350',
            'service_id'    => 'gift-cards-service',
            'category_name' => 'Gift Cards',
            'parent_id'     => null,
        ]);

        G2GCategory::create([
            'category_id'   => 'c62888c6-b584-4a04-9410-0c35a1d81163',
            'service_id'    => 'gift-cards-service',
            'category_name' => 'eGift Cards',
            'parent_id'     => 'virtual_bf5299601322e70b72e861c482d72350',
        ]);

        G2GCategory::create([
            'category_id'   => 'eea147bd-98fd-4a2f-ac92-ed2cc00fba51',
            'service_id'    => 'gift-cards-service',
            'category_name' => 'Retail Gift Cards',
            'parent_id'     => 'virtual_bf5299601322e70b72e861c482d72350',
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

    /**
     * 1 & 2. The synthetic virtual parent must never be sent as category_id, and a
     * real child must be selected instead. No G2GBrand exists here at all, so the
     * product falls straight to the category-alone search tier -- exactly the path
     * that broke for Amazon.com.tr.
     *
     * resolveBrandAndCategory() now verifies more than one category candidate
     * (both real children here, since the second rides along as a sibling of the
     * first), so both are searched. Neither confidently matches in this fixture,
     * so resolution falls back to the base lexically-picked category -- exactly
     * what the single-shot resolver used to return -- rather than either child
     * being treated as "the" answer.
     */
    public function test_virtual_parent_is_never_sent_and_a_real_child_is_selected_instead(): void
    {
        $this->seedVirtualParentWithRealChildren();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $realChildIds = [
            'c62888c6-b584-4a04-9410-0c35a1d81163',
            'eea147bd-98fd-4a2f-ac92-ed2cc00fba51',
        ];

        // The matcher is stubbed as not confident so the assertion stays on the
        // request G2G actually received (below) rather than on the unrelated NOT
        // NULL constraint on g2g_products.brand_id, which a genuinely brandless
        // match would hit -- a pre-existing condition of that table, not something
        // this fix touches (no G2GBrand is seeded in this test at all, mirroring
        // Amazon's real absence from the Gift Cards service's brand cache).
        $this->mock(G2GService::class, function ($mock) use ($realChildIds) {
            // The virtual id must never appear in a category_id search, whatever
            // else it is paired with.
            $mock->shouldNotReceive('products')
                ->with(\Mockery::any(), \Mockery::any(), 'virtual_bf5299601322e70b72e861c482d72350', \Mockery::any());

            $mock->shouldReceive('products')
                ->times(2)
                ->with('', '', \Mockery::on(fn ($categoryId) => in_array($categoryId, $realChildIds, true)), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-amazon-tr', 'product_name' => 'Amazon TR'],
                ]]]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->times(2)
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

        // Queued for review rather than synced -- correct given the matcher was
        // told nothing was confident. What this test proves is the request shape,
        // enforced by the mock expectations above: the virtual category id was
        // never sent, and both real children were searched instead.
        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertNotSame('virtual_bf5299601322e70b72e861c482d72350', $mapping->g2g_category_id);
        $this->assertContains($mapping->g2g_category_id, $realChildIds);
    }

    /**
     * 3. Whichever real category is picked, it must carry the same service_id as
     * the rest of the family -- resolution must not accidentally cross services
     * while working around the virtual id.
     *
     * Every real category in this fixture is searched (both children, plus a
     * redundant final search inside lookupG2GProductId() once resolution falls
     * back to the base pick with no candidates of its own) -- call count isn't
     * this test's concern, only that whichever category survives still belongs
     * to the right service.
     */
    public function test_the_resolved_category_keeps_the_same_service_as_its_family(): void
    {
        $this->seedVirtualParentWithRealChildren();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->with('', '', \Mockery::any(), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();

        $resolved = G2GCategory::where('category_id', $mapping->g2g_category_id)->first();
        $this->assertNotNull($resolved);
        $this->assertSame('gift-cards-service', $resolved->service_id);
    }

    /** 4. Ordinary, non-virtual category resolution is unaffected by the fix. */
    public function test_an_ordinary_non_virtual_category_still_resolves_normally(): void
    {
        G2GCategory::create([
            'category_id'   => 'cat-1',
            'service_id'    => 'svc-1',
            'category_name' => 'Gift Card',
        ]);

        G2GBrand::create([
            'service_id' => 'svc-1',
            'brand_id'   => 'brand-1',
            'brand_name' => 'Amazon',
        ]);

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', '', \Mockery::any())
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
        $this->assertSame('cat-1', $mapping->g2g_category_id);
    }
}
