<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceMatchReview;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * G2G's /v2/products is paginated at 100 per page, and lookupG2GProductId() used
 * to look at page one only -- so a brand with many regional variants (Amazon,
 * Apple, Google, Razer, ...) could have its actual candidate sitting on page two
 * or later and never be seen at all. Product #1668 ("Amazon.com.tr 100 TRY") hit
 * exactly this: "Gift Cards > Amazon > TR" existed on G2G but only page one's 100
 * results were ever fetched, and it wasn't among them.
 *
 * These tests cover searchG2GProductsPaginated(): it follows `payload.after`
 * across pages, and stops as soon as a confident match is found in what's been
 * fetched so far, a page comes back with nothing further to fetch, or
 * MAX_PRODUCT_SEARCH_PAGES is reached. G2GProductMatcher itself is left real
 * (not mocked) in these tests, since the pagination logic's job is specifically
 * to decide *when to keep asking G2G for more candidates*, which only makes
 * sense to assert against real confidence scoring.
 */
class G2GProductSearchPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $product = Product::create([
            'slug'           => 'amazon-com-tr-100-try',
            'name'           => 'Amazon.com.tr 100 TRY',
            'category'       => 'Gift Card',
            'store_category' => 'gift_cards',
            'brand_slug'     => 'amazon',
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

    /** A single, real (non-virtual) category so resolution always falls to the category-alone tier. */
    private function seedCategory(): void
    {
        G2GCategory::create([
            'category_id'   => 'cat-1',
            'service_id'    => 'svc-1',
            'category_name' => 'Gift Card',
        ]);
    }

    /**
     * Category plus an in-service brand, which routes lookupG2GProductId() to the
     * service+brand tier instead of category-alone -- used only by the tests that
     * need a full, successful sync (G2GProduct::updateOrCreate() has a pre-existing
     * NOT NULL constraint on brand_id, unrelated to this fix, that a genuinely
     * brandless confident match would hit).
     */
    private function seedCategoryAndBrand(): void
    {
        $this->seedCategory();

        G2GBrand::create([
            'service_id' => 'svc-1',
            'brand_id'   => 'brand-1',
            'brand_name' => 'Amazon',
        ]);
    }

    private function candidate(string $name, string $id): array
    {
        return ['product_id' => $id, 'product_name' => $name];
    }

    /** A full page of candidates that share no brand with "amazon", so the matcher never turns confident on them. */
    private function noiseCandidates(int $count, string $prefix): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $this->candidate("Gift Cards > Zalando > PL", "{$prefix}-{$i}");
        }
        return $out;
    }

    // -------------------------------------------------------- multi-page matching

    /** The actual #1668 failure: the real candidate only exists on a later page. */
    public function test_a_confident_match_on_a_later_page_is_found(): void
    {
        $this->seedCategoryAndBrand();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', '', \Mockery::any())
                ->andReturn([
                    'payload' => [
                        'product_list' => $this->noiseCandidates(3, 'page1'),
                        'after'        => 'cursor-1',
                    ],
                ]);

            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', '', \Mockery::any(), 'cursor-1')
                ->andReturn([
                    'payload' => [
                        'product_list' => [$this->candidate('Gift Cards > Amazon > TR', 'amazon-tr')],
                    ],
                ]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('amazon-tr', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-amazon-tr']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status);
        $this->assertSame('amazon-tr', $mapping->g2g_product_id);
    }

    // ------------------------------------------------------------ cursor handling

    /** The exact cursor from each page's response.payload.after must be sent on the next request, in order. */
    public function test_the_after_cursor_from_each_page_is_forwarded_to_the_next_request(): void
    {
        $this->seedCategory();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->ordered()
                ->with('', '', 'cat-1', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => $this->noiseCandidates(2, 'p1'), 'after' => 'cursor-a']]);

            $mock->shouldReceive('products')
                ->once()
                ->ordered()
                ->with('', '', 'cat-1', \Mockery::any(), 'cursor-a')
                ->andReturn(['payload' => ['product_list' => $this->noiseCandidates(2, 'p2'), 'after' => 'cursor-b']]);

            $mock->shouldReceive('products')
                ->once()
                ->ordered()
                ->with('', '', 'cat-1', \Mockery::any(), 'cursor-b')
                ->andReturn(['payload' => ['product_list' => []]]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        // Never matched anything -- proves the assertion is on the request shape
        // above (Mockery's own expectations), not on a successful sync.
        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }

    /** An empty page ends pagination -- no `after` is sent for a page that was never fetched. */
    public function test_pagination_stops_once_a_page_returns_no_further_results(): void
    {
        $this->seedCategory();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-1', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => $this->noiseCandidates(1, 'p1'), 'after' => 'cursor-a']]);

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-1', \Mockery::any(), 'cursor-a')
                ->andReturn(['payload' => ['product_list' => []]]);

            // No third call -- the empty second page must end the search.
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }

    // ------------------------------------------------------- early exit / no-op

    /** A confident match on page one must not trigger a second request, even though more pages exist. */
    public function test_pagination_does_not_fetch_a_further_page_once_confident(): void
    {
        $this->seedCategoryAndBrand();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once() // strictly one call: a second would fail this expectation
                ->with('svc-1', 'brand-1', '', \Mockery::any())
                ->andReturn([
                    'payload' => [
                        'product_list' => [$this->candidate('Gift Cards > Amazon > TR', 'amazon-tr')],
                        // 'after' present -- more pages exist on G2G's side, but
                        // they must never be requested once this page is confident.
                        'after' => 'cursor-1',
                    ],
                ]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('amazon-tr', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-amazon-tr']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status);
        $this->assertSame('amazon-tr', $mapping->g2g_product_id);
    }

    /**
     * A single-page result (no `after` in the response at all) must call
     * products() exactly once -- the ordinary case, unchanged by pagination.
     */
    public function test_a_single_page_response_makes_only_one_request(): void
    {
        $this->seedCategoryAndBrand();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', '', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [$this->candidate('Gift Cards > Amazon > TR', 'amazon-tr')]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-amazon-tr']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status);
    }

    // --------------------------------------------------------- page-limit cap

    /**
     * An enormous brand's own listing that never turns up a confident match,
     * and always hands back another cursor, must stop at MAX_PRODUCT_SEARCH_PAGES
     * (10) requests rather than following `after` forever. This is the
     * service+brand tier -- the one MAX_PRODUCT_SEARCH_PAGES still governs
     * after MAX_CATEGORY_ONLY_SEARCH_PAGES was introduced for the separate
     * category-alone tier below.
     */
    public function test_brand_scoped_search_stops_at_ten_pages(): void
    {
        $this->seedCategoryAndBrand();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            // First call has no `after`.
            $mock->shouldReceive('products')
                ->once()
                ->with('svc-1', 'brand-1', '', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => $this->noiseCandidates(1, 'p0'), 'after' => 'cursor-0']]);

            // Every subsequent call always returns another cursor, so nothing
            // but the page cap can end this search. Exactly 9 more calls (10
            // total) must occur -- a 10th `after` value is offered but a call
            // for it is never made, since no more() expectation covers it.
            for ($i = 1; $i <= 9; $i++) {
                $mock->shouldReceive('products')
                    ->once()
                    ->with('svc-1', 'brand-1', '', \Mockery::any(), "cursor-" . ($i - 1))
                    ->andReturn(['payload' => ['product_list' => $this->noiseCandidates(1, "p{$i}"), 'after' => "cursor-{$i}"]]);
            }
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        // Never matched anything -- what this test actually proves is the call
        // count, enforced by Mockery's own `->once()` expectations above (10
        // total, no more): a request for "cursor-9" would fail the test.
        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }

    /**
     * The category-alone tier -- reached only once the brand isn't known
     * locally at all, so it carries no brand filter and can see every brand's
     * products under the category -- gets its own, higher bound
     * (MAX_CATEGORY_ONLY_SEARCH_PAGES = 20) rather than the brand-scoped
     * tiers' 10, since it is the one tier a real category (this catalogue's
     * own "Accounts" category already has 999 recorded products) can
     * plausibly exceed.
     */
    public function test_category_only_search_can_continue_to_twenty_pages(): void
    {
        $this->seedCategory();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-1', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => $this->noiseCandidates(1, 'p0'), 'after' => 'cursor-0']]);

            // 19 more calls (20 total) -- a 21st would fail this test, since no
            // expectation covers "cursor-19".
            for ($i = 1; $i <= 19; $i++) {
                $mock->shouldReceive('products')
                    ->once()
                    ->with('', '', 'cat-1', \Mockery::any(), "cursor-" . ($i - 1))
                    ->andReturn(['payload' => ['product_list' => $this->noiseCandidates(1, "p{$i}"), 'after' => "cursor-{$i}"]]);
            }
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }

    /** The category-alone tier's higher cap must not disable its own early exit. */
    public function test_category_only_search_still_stops_early_on_a_confident_match(): void
    {
        $this->seedCategory();

        $product = $this->product();
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once() // strictly one call: a second would fail this expectation
                ->with('', '', 'cat-1', \Mockery::any())
                ->andReturn([
                    'payload' => [
                        'product_list' => [$this->candidate('Gift Cards > Amazon > TR', 'amazon-tr')],
                        // 'after' present -- more pages exist on G2G's side, but
                        // they must never be requested once this page is confident,
                        // however high the tier's own page cap is.
                        'after' => 'cursor-1',
                    ],
                ]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        // What this test actually proves is the call count: Mockery's own
        // ->once() expectation above means a second request (the "after":
        // "cursor-1" page that a lower cap would still have room to fetch)
        // would fail it outright. The candidate here carries no brand_id of
        // its own (the category-alone tier's whole point), which is a
        // separate, pre-existing constraint elsewhere in the job -- unrelated
        // to this fix -- that lands the mapping on "failed" rather than a
        // successful sync; that downstream status is not what this test is
        // about.
        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('failed', $mapping->status);
    }
}
