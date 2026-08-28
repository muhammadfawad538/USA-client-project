<?php

namespace Tests\Feature;

use App\Services\Marketplaces\Connectors\G2AMarketplace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * G2A, as a place we sell.
 *
 * Corrected on 24 Aug. It was briefly built as a supplier, on a misreading of
 * "import API" — from a seller's side that means importing our products into their
 * catalogue, not buying from it. The client: "we are definitely only selling on their
 * platform."
 *
 * The payload shapes here were confirmed against their sandbox by submitting partial
 * bodies and reading the validation errors back, not taken from documentation.
 */
class G2AMarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://sandboxapi.g2a.com';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'services.g2a.api_hash'            => 'test-hash',
            'services.g2a.api_secret'          => 'test-secret',
            'services.g2a.base_url'            => self::HOST,
            'services.live_guard.g2a_store_writes' => true,
        ]);
    }

    private function fakeToken(): array
    {
        return [self::HOST.'/oauth/token' => Http::response(['access_token' => 'tok-1', 'expires_in' => 300])];
    }

    // ----------------------------------------------------------------- setup

    public function test_it_is_not_configured_without_credentials(): void
    {
        config(['services.g2a.api_hash' => null, 'services.g2a.api_secret' => null]);

        $this->assertFalse((new G2AMarketplace())->isConfigured());
    }

    /**
     * The one that matters most.
     *
     * The same credentials authenticate against the sandbox and the live host, so the
     * base URL is the only thing between a test and a real listing that G2A bills for.
     * It defaults to the sandbox, including when the env var is present but empty.
     */
    public function test_the_default_host_is_the_sandbox(): void
    {
        config(['services.g2a.base_url' => null]);
        $this->assertTrue((new G2AMarketplace())->isSandbox());

        config(['services.g2a.base_url' => '']);
        $this->assertTrue((new G2AMarketplace())->isSandbox(), 'A blank setting must not produce an empty base URL');
    }

    public function test_the_production_host_is_not_reported_as_sandbox(): void
    {
        config(['services.g2a.base_url' => 'https://api.g2a.com']);

        $this->assertFalse((new G2AMarketplace())->isSandbox());
    }

    // ------------------------------------------------------------------ auth

    public function test_a_token_is_fetched_once_and_reused(): void
    {
        Http::fake($this->fakeToken() + [self::HOST.'/v3/sales/offers*' => Http::response(['data' => []])]);

        $g2a = new G2AMarketplace();
        $g2a->offers();
        $g2a->offers();

        Http::assertSentCount(3);   // one token, two reads
    }

    /** Sandbox and production must never share a cached token. */
    public function test_sandbox_and_production_tokens_are_cached_separately(): void
    {
        Http::fake([
            self::HOST.'/oauth/token'         => Http::response(['access_token' => 'sandbox-token']),
            'https://api.g2a.com/oauth/token' => Http::response(['access_token' => 'live-token']),
        ]);

        $this->assertSame('sandbox-token', (new G2AMarketplace())->accessToken());

        config(['services.g2a.base_url' => 'https://api.g2a.com']);
        $this->assertSame('live-token', (new G2AMarketplace())->accessToken());
    }

    public function test_refused_credentials_are_reported_clearly(): void
    {
        Http::fake([self::HOST.'/oauth/token' => Http::response(['error' => 'invalid_client'], 401)]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/refused the credentials/');

        (new G2AMarketplace())->accessToken();
    }

    // ----------------------------------------------------------------- reads

    public function test_it_reads_our_offers(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers*' => Http::response(['data' => [
                ['id' => 'f18746ba', 'price' => '4.99', 'status' => 'inactive'],
            ]]),
        ]);

        $offers = (new G2AMarketplace())->offers();

        $this->assertCount(1, $offers);
        $this->assertSame('f18746ba', $offers[0]['id']);
    }

    /** A read failing must not take a sync down with it. */
    public function test_a_failed_read_returns_nothing_rather_than_throwing(): void
    {
        Http::fake($this->fakeToken() + [self::HOST.'/v3/sales/offers*' => Http::response([], 500)]);

        $this->assertSame([], (new G2AMarketplace())->offers());
    }

    // ---------------------------------------------------------------- writes

    /**
     * The guard that stands between a catalogue run and a bill.
     *
     * G2A charges per offer created, and the switch is separate from G2G's so that
     * enabling one marketplace never implies the other.
     */
    public function test_creating_an_offer_is_refused_while_the_guard_is_closed(): void
    {
        config(['services.live_guard.g2a_store_writes' => false]);
        Http::fake();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/G2A charges per offer created/');

        (new G2AMarketplace())->createOffer(['product_id' => '10000032198001', 'price' => 5.99]);
    }

    public function test_the_g2g_switch_does_not_open_g2a(): void
    {
        config([
            'services.live_guard.g2a_store_writes' => false,
            'services.live_guard.g2g_store_writes' => true,
        ]);
        Http::fake();

        $this->expectException(\RuntimeException::class);

        (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);
    }

    /**
     * The payload shape, pinned.
     *
     * `price` is an object keyed `retail` holding a string. The obvious guess —
     * `price.amount` with a currency, which is what their GET response looks like —
     * is rejected by their own validator with `variant.price.retail: invalid_value`.
     */
    public function test_an_offer_is_sent_in_the_shape_g2a_validates(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response(['data' => ['offerId' => 'new-offer']], 201),
        ]);

        $result = (new G2AMarketplace())->createOffer([
            'product_id' => '10000032198001',
            'price'      => 5.9,
            'quantity'   => 3,
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('new-offer', $result['offer_id']);

        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/v3/sales/offers') || $request->method() !== 'POST') {
                return false;
            }

            $variant = $request['variants'][0];

            return $request['offerType'] === 'dropshipping'
                && $variant['productId'] === '10000032198001'
                && $variant['price'] === ['retail' => '5.90']
                && $variant['inventory'] === ['size' => 3]
                && $variant['visibility'] === 'retail'
                && $variant['active'] === true;
        });
    }

    /**
     * A repeat is not a failure.
     *
     * G2A allows one offer per product and answers a duplicate with 409 carrying the
     * existing offer id, which is exactly what an idempotent create should do. Treating
     * it as an error would have a retry look like a broken listing.
     */
    public function test_a_duplicate_offer_returns_the_existing_one(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response([
                'status' => 409,
                'code'   => 'Offer already exists',
                'data'   => ['offerId' => 'f18746ba-ccb7-45e2-88e8-4fe67881a147'],
            ], 409),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '10000032198001', 'price' => 5.99]);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['existing']);
        $this->assertSame('f18746ba-ccb7-45e2-88e8-4fe67881a147', $result['offer_id']);
    }

    /** Their validation errors name the field, so they are reported rather than swallowed. */
    public function test_a_rejected_offer_reports_which_field_failed(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response([
                'message' => 'Wrong data provided',
                'errors'  => [['field' => 'variants[0].inventory', 'code' => 'required']],
            ], 400),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('inventory', $result['error']);
    }

    public function test_deleting_an_offer_is_also_guarded(): void
    {
        config(['services.live_guard.g2a_store_writes' => false]);
        Http::fake();

        $this->expectException(\RuntimeException::class);

        (new G2AMarketplace())->deleteOffer('some-offer');
    }
}
