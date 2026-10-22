<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2AJob;
use App\Models\G2AProduct;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceMatchReview;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Models\SyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * G2A product/offer synchronisation.
 *
 * A product_id override (MarketplaceProductOverride, match_method =
 * product_id) always wins outright and is never re-scored. Otherwise this
 * job now matches automatically against the locally-cached G2A catalogue
 * (g2a_products) via G2AProductMatcher: a confident match is used directly,
 * exactly like a pinned override; ambiguous/no-match/no-catalogue-at-all
 * fails closed to Match Review instead of guessing.
 *
 * Every test runs against the sandbox host with live writes explicitly
 * enabled only for the duration of the test, the same pattern
 * G2AMarketplaceTest already uses -- nothing here ever reaches the live G2A
 * API.
 */
class SyncProductToG2AJobTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://sandboxapi.g2a.com';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'services.g2a.api_hash'                => 'test-hash',
            'services.g2a.api_secret'               => 'test-secret',
            'services.g2a.base_url'                 => self::HOST,
            'services.live_guard.g2a_store_writes'   => true,
        ]);
    }

    private function fakeToken(): array
    {
        return [self::HOST.'/oauth/token' => Http::response(['access_token' => 'tok-1', 'expires_in' => 300])];
    }

    private function product(string $name = 'Example Game Steam Key GLOBAL'): Product
    {
        $product = Product::create([
            'slug' => str($name)->slug()->value().'-'.uniqid(),
            'name' => $name,
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-'.$product->id,
            'cost_price'      => 10.00,
            'currency'        => 'EUR',
            'stock_available' => true,
            'stock_quantity'  => 25,
            'is_paused'       => false,
        ]);

        return $product;
    }

    private function enableG2A(Product $product): MarketplaceListing
    {
        return MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2A,
            'is_enabled'  => true,
            'status'      => MarketplaceListing::STATUS_NOT_LISTED,
        ]);
    }

    private function pinOverride(Product $product, string $g2aProductId): MarketplaceProductOverride
    {
        return MarketplaceProductOverride::create([
            'marketplace'    => MarketplaceListing::MARKETPLACE_G2A,
            'product_id'     => $product->id,
            'g2g_product_id' => $g2aProductId,
            'match_method'   => MarketplaceProductOverride::METHOD_PRODUCT_ID,
        ]);
    }

    private function catalogueCandidate(string $productId, string $name): G2AProduct
    {
        return G2AProduct::create([
            'product_id' => $productId,
            'name'       => $name,
            'qty'        => 10,
        ]);
    }

    // ----------------------------------------------------------------- gating

    public function test_a_product_not_enabled_for_g2a_is_skipped_entirely(): void
    {
        $product = $this->product();
        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNothingSent();
        $this->assertSame(0, SyncLog::where('provider', 'g2a')->count());
    }

    public function test_a_pre_order_product_is_never_listed_on_g2a(): void
    {
        $product = $this->product();
        $product->update(['is_preorder' => true]);
        $this->enableG2A($product);
        $this->pinOverride($product, '10000032198001');
        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNothingSent();
    }

    public function test_a_paused_g2a_listing_is_not_pushed(): void
    {
        $product = $this->product();
        $this->enableG2A($product)->update(['status' => MarketplaceListing::STATUS_PAUSED]);
        $this->pinOverride($product, '10000032198001');
        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNothingSent();
    }

    // ----------------------------------------------------------------- unresolved mapping

    public function test_a_product_with_no_g2a_mapping_is_queued_for_manual_review(): void
    {
        $product = $this->product();
        $this->enableG2A($product);
        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNothingSent();

        $this->assertDatabaseHas('marketplace_match_reviews', [
            'marketplace' => 'g2a',
            'product_id'  => $product->id,
            'status'      => MarketplaceMatchReview::STATUS_PENDING,
        ]);

        $log = SyncLog::where('provider', 'g2a')->first();
        $this->assertSame('skipped', $log->status);
    }

    /** A search-method override is a real, recorded mapping -- just one this job cannot resolve into an id yet. */
    public function test_a_search_method_override_is_reported_not_guessed(): void
    {
        $product = $this->product();
        $this->enableG2A($product);
        MarketplaceProductOverride::create([
            'marketplace'  => MarketplaceListing::MARKETPLACE_G2A,
            'product_id'   => $product->id,
            'match_method' => MarketplaceProductOverride::METHOD_SEARCH,
            'search_term'  => 'Example Game',
        ]);
        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNothingSent();

        $review = MarketplaceMatchReview::forMarketplace('g2a')->where('product_id', $product->id)->first();
        $this->assertNotNull($review);
        $this->assertStringContainsString('Example Game', $review->reason);
    }

    // ----------------------------------------------------------------- automatic catalogue matching

    /** No override at all: a confident G2AProductMatcher result is used directly, exactly like a pinned override. */
    public function test_a_confident_automatic_match_creates_a_new_g2a_offer_without_an_override(): void
    {
        $product = $this->product('Grim Dawn Steam Key GLOBAL');
        $listing = $this->enableG2A($product);
        $this->catalogueCandidate('10000000000001', 'Grim Dawn');

        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response(['data' => ['offerId' => 'new-offer-1']], 201),
        ]);

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/v3/sales/offers') || $request->method() !== 'POST') {
                return false;
            }

            return $request['variants'][0]['productId'] === '10000000000001';
        });

        $listing->refresh();
        $this->assertSame('10000000000001', $listing->external_product_id);
        $this->assertSame(MarketplaceListing::STATUS_LISTED, $listing->status);

        $this->assertDatabaseMissing('marketplace_match_reviews', [
            'marketplace' => 'g2a',
            'product_id'  => $product->id,
            'status'      => MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }

    /** Two ambiguous candidates: fails closed to Manual Review, no offer ever pushed. */
    public function test_an_ambiguous_automatic_match_is_queued_for_manual_review_without_pushing_an_offer(): void
    {
        $product = $this->product('Nightfall Blaze Citadel Saga Steam Key GLOBAL');
        $this->enableG2A($product);
        $this->catalogueCandidate('10000000000001', 'Nightfall Blaze Realm');
        $this->catalogueCandidate('10000000000002', 'Citadel Saga Online');

        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v3/sales/offers'));

        $review = MarketplaceMatchReview::forMarketplace('g2a')->where('product_id', $product->id)->first();
        $this->assertNotNull($review);
        $this->assertSame(MarketplaceMatchReview::STATUS_PENDING, $review->status);
        $this->assertStringContainsString('Ambiguous', $review->reason);
        $this->assertSame(2, $review->candidate_count);

        $log = SyncLog::where('provider', 'g2a')->first();
        $this->assertSame('skipped', $log->status);
    }

    /** Candidates exist in the catalogue, but none of them share anything with the product: fails closed, not a guess. */
    public function test_automatic_no_match_against_a_populated_catalogue_is_queued_for_manual_review(): void
    {
        $product = $this->product('Totally Unrelated Title Steam Key GLOBAL');
        $this->enableG2A($product);
        $this->catalogueCandidate('10000000000001', 'Grim Dawn');

        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNothingSent();

        $review = MarketplaceMatchReview::forMarketplace('g2a')->where('product_id', $product->id)->first();
        $this->assertNotNull($review);
        $this->assertSame(MarketplaceMatchReview::STATUS_PENDING, $review->status);
        $this->assertSame(1, $review->candidate_count);
    }

    /** A pinned product_id override still wins outright, even when the catalogue holds a candidate the matcher itself would also confidently match. */
    public function test_a_pinned_override_wins_over_an_automatic_catalogue_match(): void
    {
        $product = $this->product('Grim Dawn Steam Key GLOBAL');
        $listing = $this->enableG2A($product);
        $this->pinOverride($product, '10000099999999');
        $this->catalogueCandidate('10000000000001', 'Grim Dawn');

        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response(['data' => ['offerId' => 'new-offer-1']], 201),
        ]);

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/v3/sales/offers') || $request->method() !== 'POST') {
                return false;
            }

            return $request['variants'][0]['productId'] === '10000099999999';
        });

        $listing->refresh();
        $this->assertSame('10000099999999', $listing->external_product_id);
    }

    // ----------------------------------------------------------------- creating an offer

    public function test_a_pinned_product_creates_a_new_g2a_offer(): void
    {
        $product = $this->product();
        $listing = $this->enableG2A($product);
        $this->pinOverride($product, '10000032198001');

        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response(['data' => ['offerId' => 'new-offer-1']], 201),
        ]);

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/v3/sales/offers') || $request->method() !== 'POST') {
                return false;
            }

            $variant = $request['variants'][0];

            return $variant['productId'] === '10000032198001' && $variant['active'] === true;
        });

        $listing->refresh();
        $this->assertSame('new-offer-1', $listing->external_offer_id);
        $this->assertSame('10000032198001', $listing->external_product_id);
        $this->assertSame('EUR', $listing->listed_currency);
        $this->assertSame(MarketplaceListing::STATUS_LISTED, $listing->status);
        $this->assertNotNull($listing->last_pushed_at);
        $this->assertNull($listing->last_error);

        $log = SyncLog::where('provider', 'g2a')->first();
        $this->assertSame('success', $log->status);
    }

    /** A second run, with an offer id already on record, updates rather than re-creates. */
    public function test_a_previously_listed_product_is_updated_not_recreated(): void
    {
        $product = $this->product();
        $listing = $this->enableG2A($product);
        $listing->update(['external_offer_id' => 'existing-offer-1']);
        $this->pinOverride($product, '10000032198001');

        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/existing-offer-1' => Http::response(['data' => ['offerId' => 'existing-offer-1']], 200),
        ]);

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v3/sales/offers/existing-offer-1') && $request->method() === 'PATCH');

        $listing->refresh();
        $this->assertSame('existing-offer-1', $listing->external_offer_id);
        $this->assertSame(MarketplaceListing::STATUS_LISTED, $listing->status);
    }

    // ----------------------------------------------------------------- stock

    public function test_an_out_of_stock_product_never_before_listed_is_skipped_without_creating_an_offer(): void
    {
        $product = $this->product();
        $product->supplierOffers()->update(['stock_available' => false]);
        $this->enableG2A($product);
        $this->pinOverride($product, '10000032198001');

        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNothingSent();

        $log = SyncLog::where('provider', 'g2a')->first();
        $this->assertSame('skipped', $log->status);
    }

    /** An already-listed product going out of stock must still be pushed, so it is marked inactive rather than left stale. */
    public function test_an_out_of_stock_product_already_listed_is_updated_to_inactive(): void
    {
        $product = $this->product();
        $product->supplierOffers()->update(['stock_available' => false]);
        $listing = $this->enableG2A($product);
        $listing->update([
            'external_offer_id' => 'existing-offer-1',
            'listed_price'      => 12.00,
            'listed_currency'   => 'EUR',
        ]);
        $this->pinOverride($product, '10000032198001');

        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/existing-offer-1' => Http::response(['data' => ['offerId' => 'existing-offer-1']], 200),
        ]);

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/v3/sales/offers/existing-offer-1')) {
                return false;
            }

            return $request['variants'][0]['active'] === false;
        });
    }

    // ----------------------------------------------------------------- safety

    public function test_live_writes_disabled_blocks_the_push_without_marking_the_listing_failed(): void
    {
        // The sandbox host is now auto-trusted regardless of the switch (see
        // LiveApiGuard::assertG2AStoreWritesAllowed()), so this safety test --
        // which is specifically about the switch being off -- must point at a
        // non-sandbox host to still exercise that path.
        config([
            'services.live_guard.g2a_store_writes' => false,
            'services.g2a.base_url'                => 'https://api.g2a.com',
        ]);

        $product = $this->product();
        $listing = $this->enableG2A($product);
        $this->pinOverride($product, '10000032198001');

        Http::fake();

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        Http::assertNothingSent();

        $listing->refresh();
        $this->assertSame(MarketplaceListing::STATUS_NOT_LISTED, $listing->status);
        $this->assertStringContainsString('G2A charges per offer created', $listing->last_error);

        $log = SyncLog::where('provider', 'g2a')->first();
        $this->assertSame('skipped', $log->status);
    }

    public function test_a_rejected_offer_marks_the_listing_failed(): void
    {
        $product = $this->product();
        $listing = $this->enableG2A($product);
        $this->pinOverride($product, '10000032198001');

        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response([
                'message' => 'Wrong data provided',
                'errors'  => [['field' => 'variants[0].inventory', 'code' => 'required']],
            ], 400),
        ]);

        (new SyncProductToG2AJob($product))->handle(app(\App\Services\Marketplaces\Connectors\G2AMarketplace::class));

        $listing->refresh();
        $this->assertSame(MarketplaceListing::STATUS_FAILED, $listing->status);
        $this->assertStringContainsString('inventory', $listing->last_error);

        $log = SyncLog::where('provider', 'g2a')->first();
        $this->assertSame('failed', $log->status);
    }

    // ----------------------------------------------------------------- the failed() hook

    public function test_the_failed_hook_leaves_a_trace_when_the_queue_itself_gives_up(): void
    {
        $product = $this->product();

        (new SyncProductToG2AJob($product))->failed(new \Exception('SyncProductToG2AJob has been attempted too many times.'));

        $this->assertDatabaseHas('sync_logs', [
            'provider' => 'g2a',
            'entity'   => 'single_product_sync',
            'status'   => 'failed',
        ]);
    }
}
