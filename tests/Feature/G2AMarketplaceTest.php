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

    // ------------------------------------------------------- products catalogue (GET /v1/products)

    /** The confirmed sandbox shape: {total, page, docs[]}, returned whole -- not unwrapped like offers(). */
    public function test_it_reads_the_product_catalogue(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response([
                'total' => 104,
                'page'  => 1,
                'docs'  => [
                    ['id' => '10000000024005', 'name' => 'Random PREMIUM 5 Keys Steam Key GLOBAL', 'qty' => 2926, 'region' => '', 'platform' => '', 'publisher' => '', 'categories' => [['id' => 189, 'name' => 'Games']]],
                ],
            ]),
        ]);

        $result = (new G2AMarketplace())->products(['page' => 1]);

        $this->assertSame(104, $result['total']);
        $this->assertSame(1, $result['page']);
        $this->assertCount(1, $result['docs']);
        $this->assertSame('10000000024005', $result['docs'][0]['id']);
    }

    public function test_it_passes_filters_through_to_the_request(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 0, 'page' => 1, 'docs' => []]),
        ]);

        (new G2AMarketplace())->products([
            'page'              => 2,
            'includeOutOfStock' => true,
            'updatedAtFrom'     => '2026-10-01',
            'updatedAtTo'       => '2026-10-07',
        ]);

        Http::assertSent(function ($request) {
            if (! str_starts_with($request->url(), self::HOST.'/v1/products')) {
                return false;
            }

            return $request['page'] === 2
                && $request['includeOutOfStock'] === true
                && $request['updatedAtFrom'] === '2026-10-01'
                && $request['updatedAtTo'] === '2026-10-07';
        });
    }

    /** A read failing must not take a catalogue sync down with it, same as offers(). */
    public function test_a_failed_product_read_returns_nothing_rather_than_throwing(): void
    {
        Http::fake($this->fakeToken() + [self::HOST.'/v1/products*' => Http::response([], 500)]);

        $this->assertSame([], (new G2AMarketplace())->products());
    }

    /** Unlike a generic failure, a rate-limit refusal must propagate -- the catalogue walk job needs to tell the two apart. */
    public function test_a_rate_limit_refusal_propagates_rather_than_being_swallowed(): void
    {
        config(['services.g2a.api_hash' => 'test-hash', 'services.g2a.api_secret' => 'test-secret']);

        // Exhaust the background budget so the next take() refuses -- the
        // same mechanism the real client() call goes through, not a mock of
        // the connector itself.
        $throttle = new \App\Services\ApiThrottle('marketplace:g2a', 30);
        while ($throttle->take(false) === null) {
            // drain the background ceiling
        }

        $this->expectException(\App\Services\Exceptions\ApiRateLimitException::class);

        (new G2AMarketplace())->products();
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
        // The sandbox host is now auto-trusted regardless of the switch (see
        // LiveApiGuard::assertG2AStoreWritesAllowed()), so this test -- about
        // the switch itself -- must point at a non-sandbox host to still
        // exercise that path.
        config([
            'services.live_guard.g2a_store_writes' => false,
            'services.g2a.base_url'                => 'https://api.g2a.com',
        ]);
        Http::fake();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/G2A charges per offer created/');

        (new G2AMarketplace())->createOffer(['product_id' => '10000032198001', 'price' => 5.99]);
    }

    public function test_the_g2g_switch_does_not_open_g2a(): void
    {
        // Pointed at the live host, not the auto-trusted sandbox -- this test
        // is specifically about one switch not substituting for the other.
        config([
            'services.live_guard.g2a_store_writes' => false,
            'services.live_guard.g2g_store_writes' => true,
            'services.g2a.base_url'                => 'https://api.g2a.com',
        ]);
        Http::fake();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/G2A charges per offer created/');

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

    // ----------------------------------------------------- async job handling (Import API 3.389.1)

    /** The confirmed, normal shape: 202 + jobId, then the job itself already carries the offer id. */
    public function test_create_offer_resolves_an_accepted_job_to_a_real_offer_id(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response(['data' => ['jobId' => 'job-1']], 202),
            self::HOST.'/v3/jobs/job-1'   => Http::response(['status' => 'completed', 'data' => ['offerId' => 'resolved-offer-1']], 200),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '10000032198001', 'price' => 5.99]);

        $this->assertTrue($result['success']);
        $this->assertSame('resolved-offer-1', $result['offer_id']);
        $this->assertFalse($result['existing']);
    }

    /** The job is not done on the first poll -- waitForJob() must keep polling rather than giving up. */
    public function test_create_offer_polls_until_the_job_completes(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response(['data' => ['jobId' => 'job-2']], 202),
            self::HOST.'/v3/jobs/job-2'   => Http::sequence()
                ->push(['status' => 'pending'], 200)
                ->push(['status' => 'completed', 'data' => ['offerId' => 'resolved-offer-2']], 200),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '10000032198001', 'price' => 5.99]);

        $this->assertTrue($result['success']);
        $this->assertSame('resolved-offer-2', $result['offer_id']);
    }

    public function test_create_offer_reports_failure_when_the_job_itself_fails(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response(['data' => ['jobId' => 'job-3']], 202),
            self::HOST.'/v3/jobs/job-3'   => Http::response(['status' => 'failed', 'message' => 'Invalid product id'], 200),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '10000032198001', 'price' => 5.99]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Invalid product id', $result['error']);
    }

    /** A job that never resolves within the poll budget is a reported failure, never guessed at as a success. */
    public function test_create_offer_reports_failure_when_the_job_never_completes(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response(['data' => ['jobId' => 'job-4']], 202),
            self::HOST.'/v3/jobs/job-4'   => Http::response(['status' => 'pending'], 200),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '10000032198001', 'price' => 5.99]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('did not finish within the poll budget', $result['error']);
    }

    public function test_create_offer_reports_failure_when_accepted_without_a_job_id(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers' => Http::response([], 202),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '10000032198001', 'price' => 5.99]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no job id', $result['error']);
    }

    // ----------------------------------------------------- update: PATCH, not PUT (Import API 3.389.1)

    public function test_update_offer_uses_patch_and_resolves_an_accepted_job(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/existing-1' => Http::response(['data' => ['jobId' => 'job-5']], 202),
            self::HOST.'/v3/jobs/job-5'               => Http::response(['status' => 'completed', 'data' => ['offerId' => 'existing-1']], 200),
        ]);

        $result = (new G2AMarketplace())->updateOffer('existing-1', ['product_id' => '10000032198001', 'price' => 6.99]);

        $this->assertTrue($result['success']);
        $this->assertSame('existing-1', $result['offer_id']);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v3/sales/offers/existing-1') && $request->method() === 'PATCH');
    }

    public function test_update_offer_reports_failure_when_the_job_fails(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/existing-2' => Http::response(['data' => ['jobId' => 'job-6']], 202),
            self::HOST.'/v3/jobs/job-6'               => Http::response(['status' => 'failed', 'message' => 'Price below floor'], 200),
        ]);

        $result = (new G2AMarketplace())->updateOffer('existing-2', ['product_id' => '10000032198001', 'price' => 0.01]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Price below floor', $result['error']);
    }

    // ----------------------------------------------------- archive: confirmed Import API 3.389.1 contract

    /** PATCH .../offers/{id} with a singular `variant` object -- not the `variants` array create()/updateOffer() send. */
    public function test_archive_offer_sends_the_documented_singular_variant_structure(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/archive-1' => Http::response(['data' => ['jobId' => 'archive-job-1']], 202),
            self::HOST.'/v3/jobs/archive-job-1'      => Http::response(['status' => 'completed'], 200),
        ]);

        (new G2AMarketplace())->archiveOffer('archive-1');

        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/v3/sales/offers/archive-1') || $request->method() !== 'PATCH') {
                return false;
            }

            return $request['variant'] === ['active' => false, 'archive' => true]
                && ! isset($request['variants']);
        });
    }

    public function test_archive_offer_sends_offer_type_dropshipping(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/archive-2' => Http::response(['data' => ['jobId' => 'archive-job-2']], 202),
            self::HOST.'/v3/jobs/archive-job-2'      => Http::response(['status' => 'completed'], 200),
        ]);

        (new G2AMarketplace())->archiveOffer('archive-2');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v3/sales/offers/archive-2')
            && ($request['offerType'] ?? null) === 'dropshipping');
    }

    /** The confirmed contract: 202 + jobId, polled to completion. Archive already knows its own offer id, so a bare "completed" status (no restated id) is still a success. */
    public function test_archive_offer_handles_202_and_jobid(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/archive-3' => Http::response(['data' => ['jobId' => 'archive-job-3']], 202),
            self::HOST.'/v3/jobs/archive-job-3'      => Http::response(['status' => 'completed'], 200),
        ]);

        $result = (new G2AMarketplace())->archiveOffer('archive-3');

        $this->assertTrue($result['success']);
        $this->assertSame('archive-3', $result['offer_id']);
    }

    public function test_archive_offer_reports_failure_when_the_job_fails(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/archive-4' => Http::response(['data' => ['jobId' => 'archive-job-4']], 202),
            self::HOST.'/v3/jobs/archive-job-4'      => Http::response(['status' => 'failed', 'message' => 'Offer already archived'], 200),
        ]);

        $result = (new G2AMarketplace())->archiveOffer('archive-4');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('already archived', $result['error']);
    }

    public function test_archiving_an_offer_is_also_guarded(): void
    {
        config(['services.live_guard.g2a_store_writes' => false]);
        Http::fake();

        $this->expectException(\RuntimeException::class);

        (new G2AMarketplace())->archiveOffer('some-offer');
    }

    // ----------------------------------------------------- delete: its own documented operation (Import API 3.389.1), no archive-first rule

    /** The confirmed contract: DELETE returns 200 (not 202) with a jobId, still polled the same way. */
    public function test_delete_offer_handles_200_and_jobid(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/to-delete-1' => Http::sequence()
                ->push(['data' => ['jobId' => 'delete-job-1']], 200),
            self::HOST.'/v3/jobs/delete-job-1' => Http::response(['status' => 'completed'], 200),
        ]);

        $result = (new G2AMarketplace())->deleteOffer('to-delete-1');

        $this->assertTrue($result['success']);

        // Exactly one call to the offer itself -- no archive step precedes it.
        $calls = Http::recorded(fn ($request) => str_ends_with($request->url(), '/v3/sales/offers/to-delete-1'))->values();
        $this->assertCount(1, $calls);
        $this->assertSame('DELETE', $calls[0][0]->method());
    }

    /** A 200 with no jobId at all is also a valid, synchronous-success shape for delete specifically. */
    public function test_delete_offer_treats_a_plain_200_as_success(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/to-delete-2' => Http::response([], 200),
        ]);

        $result = (new G2AMarketplace())->deleteOffer('to-delete-2');

        $this->assertTrue($result['success']);
    }

    public function test_delete_offer_failure_does_not_report_success(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/to-delete-3' => Http::response(['message' => 'Offer not found'], 404),
        ]);

        $result = (new G2AMarketplace())->deleteOffer('to-delete-3');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not found', $result['error']);
    }

    /** The job itself failing after a 200+jobId delete response must also not be reported as success. */
    public function test_delete_offer_reports_failure_when_the_job_fails(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/to-delete-4' => Http::response(['data' => ['jobId' => 'delete-job-4']], 200),
            self::HOST.'/v3/jobs/delete-job-4'         => Http::response(['status' => 'failed', 'message' => 'Offer has pending orders'], 200),
        ]);

        $result = (new G2AMarketplace())->deleteOffer('to-delete-4');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('pending orders', $result['error']);
    }

    public function test_deleting_an_offer_no_longer_requires_archiving_first(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v3/sales/offers/to-delete-5' => Http::response([], 200),
        ]);

        (new G2AMarketplace())->deleteOffer('to-delete-5');

        // Exactly one request to the offer itself, a DELETE -- no preceding
        // PATCH/archive call of any kind.
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v3/sales/offers/to-delete-5') && $request->method() === 'PATCH');
    }

    // ----------------------------------------- orders (reads, GET /v4/sales/orders)

    public function test_it_reads_our_orders(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v4/sales/orders*' => Http::response(['data' => [
                ['order_id' => 'ORDER-1', 'status' => 'delivery'],
            ]]),
        ]);

        $result = (new G2AMarketplace())->orders();

        $this->assertSame('ORDER-1', $result['data'][0]['order_id']);
    }

    public function test_a_failed_orders_read_returns_nothing_rather_than_throwing(): void
    {
        Http::fake($this->fakeToken() + [self::HOST.'/v4/sales/orders*' => Http::response([], 500)]);

        $this->assertSame([], (new G2AMarketplace())->orders());
    }

    public function test_it_reads_a_single_order(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v4/sales/orders/ORDER-1' => Http::response(['order_id' => 'ORDER-1', 'status' => 'completed']),
        ]);

        $result = (new G2AMarketplace())->order('ORDER-1');

        $this->assertSame('completed', $result['status']);
    }

}
