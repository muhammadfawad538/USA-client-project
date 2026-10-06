<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\Settings;
use App\Models\SupplierProductOffer;
use App\Services\G2GProductMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Product 2892 on staging: productAttributes(g2g_product_id) returned 200 with
 * valid attributes, but upsertOffer()'s PATCH to the cached g2g_offer_id 404'd --
 * the offer was deleted/expired on G2G's side, the product id was never the
 * problem. The old code treated every "(Status: 404)" from upsertOffer() as a
 * stale product id and re-matched a product that didn't need it. These tests run
 * against the real upsertOffer() implementation (only productAttributes() and the
 * matcher are mocked) with Http::fake() standing in for G2G itself, so the actual
 * PATCH-then-POST request sequence is exercised, not just the exception mapping.
 */
class G2GStaleOfferIdRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_OFFER_ID = 'G1789777711652XK';
    private const PRODUCT_ID = '546fb14e-3dcb-483d-8115-a96828588f48';

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_api_key', 'value' => 'key']);
        Settings::create(['key' => 'g2g_user_id', 'value' => 'user']);
        Settings::create(['key' => 'g2g_secret_key', 'value' => 'secret']);
        Settings::create(['key' => 'g2g_base_url', 'value' => 'https://open-api.g2g.test']);

        // upsertOffer() calls the real LiveApiGuard check -- nothing here ever
        // reaches a real network call (Http::fake() below intercepts it), so
        // enabling the guard in tests carries none of the real-world risk it
        // exists to prevent.
        config(['services.live_guard.g2g_store_writes' => true]);
    }

    private function product(): Product
    {
        $product = Product::create([
            'slug'       => 'zalando-25-eur-fr',
            'name'       => 'Zalando 25 EUR FR',
            'category'   => 'Gift Card',
            'brand_slug' => 'zalando',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-1',
            'cost_price'      => 20.00,
            'currency'        => 'EUR',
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

    private function partialMockG2GService(): void
    {
        // Mocking an already-constructed instance (rather than the class name)
        // so the real constructor runs first and $baseUrl/etc. are initialized --
        // makePartial() on the bare class name skips the constructor entirely.
        $g2gService = \Mockery::mock(app(\App\Services\G2GService::class))->makePartial();
        $g2gService->shouldReceive('productAttributes')
            // pushG2GOffer() fetches attributes on both the failed PATCH attempt
            // and the retry -- the product id is valid both times, so this call
            // legitimately succeeds twice, not once.
            ->twice()
            ->with(self::PRODUCT_ID, \Mockery::any())
            ->andReturn(['payload' => ['attribute_group_list' => []]]);

        $this->app->instance(\App\Services\G2GService::class, $g2gService);
    }

    public function test_a_stale_offer_id_404s_on_patch_and_recovers_via_a_new_post_create(): void
    {
        $product = $this->product();

        $mapping = G2GProductMapping::create([
            'product_id'     => $product->id,
            'g2g_product_id' => self::PRODUCT_ID,
            'g2g_offer_id'   => self::OLD_OFFER_ID,
        ]);

        Http::fake([
            '*/v2/offers/' . self::OLD_OFFER_ID => Http::response(
                ['code' => 40401, 'message' => 'The requested resource does not exist.'],
                404
            ),
            '*/v2/offers' => Http::response(
                ['payload' => ['offer_id' => 'G_NEW_OFFER_999']],
                200
            ),
        ]);

        $this->partialMockG2GService();

        // The matcher/catalog lookup must never be consulted -- a stale offer id
        // is not a reason to re-match the product.
        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldNotReceive('match');
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        // The actual request sequence: PATCH the dead offer id first, then POST a
        // fresh one once it's cleared.
        Http::assertSentInOrder([
            function ($request) {
                return $request->method() === 'PATCH'
                    && str_contains((string) $request->url(), '/v2/offers/' . self::OLD_OFFER_ID);
            },
            function ($request) {
                return $request->method() === 'POST'
                    && str_ends_with((string) $request->url(), '/v2/offers');
            },
        ]);

        $mapping->refresh();
        $this->assertSame(self::PRODUCT_ID, $mapping->g2g_product_id, 'The valid product id must be left untouched.');
        $this->assertSame('G_NEW_OFFER_999', $mapping->g2g_offer_id, 'The new offer id from the POST must be saved.');
        $this->assertSame('synced', $mapping->status);
        $this->assertNull($mapping->error);
    }

    public function test_a_second_failure_after_creating_a_new_offer_does_not_retry_again(): void
    {
        $product = $this->product();

        $mapping = G2GProductMapping::create([
            'product_id'     => $product->id,
            'g2g_product_id' => self::PRODUCT_ID,
            'g2g_offer_id'   => self::OLD_OFFER_ID,
        ]);

        Http::fake([
            '*/v2/offers/' . self::OLD_OFFER_ID => Http::response(
                ['code' => 40401, 'message' => 'The requested resource does not exist.'],
                404
            ),
            // The retry's own POST create also fails -- this must be the last call.
            '*/v2/offers' => Http::response(
                ['code' => 42200, 'message' => 'invalid wholesale_details'],
                422
            ),
        ]);

        $this->partialMockG2GService();

        dispatch_sync(new SyncProductToG2GJob($product));

        Http::assertSentCount(2);

        $mapping->refresh();
        $this->assertSame('failed', $mapping->status);
        // The offer id was already cleared before the retry, and the retry never
        // returned a new one, so it stays cleared rather than falling back to the
        // dead id.
        $this->assertNull($mapping->g2g_offer_id);
        $this->assertSame(self::PRODUCT_ID, $mapping->g2g_product_id);
    }

    public function test_a_stale_product_id_is_still_recovered_when_the_offer_id_is_fine(): void
    {
        // Regression guard: the product-id recovery path must still work
        // unmodified now that upsertOffer() distinguishes the two 404 causes.
        G2GCategory::create([
            'category_id'   => 'cat-1',
            'service_id'    => 'svc-1',
            'category_name' => 'Gift Card',
        ]);

        G2GBrand::create([
            'service_id' => 'svc-1',
            'brand_id'   => 'brand-1',
            'brand_name' => 'Zalando',
        ]);

        $product = $this->product();

        $mapping = G2GProductMapping::create([
            'product_id'      => $product->id,
            'g2g_product_id'  => 'dead-product-id',
            'g2g_category_id' => 'cat-1',
        ]);

        $g2gService = \Mockery::mock(\App\Services\G2GService::class);
        $g2gService->shouldReceive('productAttributes')
            ->once()
            ->with('dead-product-id', \Mockery::any())
            ->andThrow(new \App\Services\Exceptions\G2GProductNotFoundException('dead-product-id'));

        $g2gService->shouldReceive('products')
            ->andReturn(['payload' => ['product_list' => [
                ['product_id' => 'fresh-product-id', 'product_name' => 'Zalando 25 EUR FR'],
            ]]]);

        $g2gService->shouldReceive('productAttributes')
            ->once()
            ->with('fresh-product-id', \Mockery::any())
            ->andReturn(['payload' => ['attribute_group_list' => []]]);

        $g2gService->shouldReceive('upsertOffer')
            ->once()
            ->andReturn(['payload' => ['offer_id' => 'offer-fresh']]);

        $this->app->instance(\App\Services\G2GService::class, $g2gService);

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')->once()->andReturn([
                'product'   => ['product_id' => 'fresh-product-id', 'product_name' => 'Zalando 25 EUR FR'],
                'score'     => 1.0,
                'confident' => true,
                'reason'    => 'test fixture: confident match',
                'runner_up' => null,
                'parsed'    => [],
            ]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping->refresh();
        $this->assertSame('fresh-product-id', $mapping->g2g_product_id);
        $this->assertSame('synced', $mapping->status);
    }
}
