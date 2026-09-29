<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * G2GService::authHeaders() used to fold a non-empty $params array into the
 * signed canonical string ($endpoint . '?' . $queryString . ...). brands() is
 * the only caller that ever passes a non-empty $params -- its `after` cursor,
 * on every page beyond the first -- so every brands() request past page one
 * signed a string G2G's server never expected, and failed with a 40100001
 * "Signature Mismatched" error. Confirmed live against the real API: this is
 * exactly why brand sync never got past roughly a service's first ~1,000
 * brands, for every service that had more than one page's worth.
 *
 * fetchProducts() -- the method behind /v2/products, used for both the bulk
 * product-catalogue walk and live push-time matching -- was never affected,
 * because it has always signed the bare endpoint only, ignoring its own query
 * parameters entirely. That is the scheme authHeaders() now matches, rather
 * than inventing a third one.
 *
 * authHeaders() is reached here the same way CredentialRotationTest reaches a
 * different connector's own authHeaders(): by reflection, since it is
 * protected and its correctness is exactly what a live API call depends on.
 */
class G2GBrandSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY    = 'test-api-key';
    private const USER_ID    = 'test-user-id';
    private const SECRET_KEY = 'test-secret-key';

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_api_key', 'value' => self::API_KEY]);
        Settings::create(['key' => 'g2g_user_id', 'value' => self::USER_ID]);
        Settings::create(['key' => 'g2g_secret_key', 'value' => self::SECRET_KEY]);
    }

    /** @return array{0: array<string,string>} */
    private function authHeaders(string $endpoint, array $params = []): array
    {
        $g2g = app(G2GService::class);

        $method = new ReflectionMethod($g2g, 'authHeaders');
        $method->setAccessible(true);

        return $method->invoke($g2g, $endpoint, $params);
    }

    /**
     * The exact formula fetchProducts() already uses, and now authHeaders()
     * uses too: the bare endpoint, never a query string, regardless of params.
     */
    private function expectedSignature(string $endpoint, string $timestamp): string
    {
        return hash_hmac(
            'sha256',
            $endpoint.self::API_KEY.self::USER_ID.$timestamp,
            self::SECRET_KEY
        );
    }

    /** Page 1 of a brands() walk sends no params at all -- this must keep working exactly as before. */
    public function test_brands_page_one_with_no_params_signs_correctly(): void
    {
        $endpoint = '/v2/services/svc-1/brands';

        $headers = $this->authHeaders($endpoint);

        $this->assertSame(
            $this->expectedSignature($endpoint, $headers['g2g-timestamp']),
            $headers['g2g-signature']
        );
    }

    /**
     * The actual fix, proven directly: a request carrying the `after` cursor
     * must sign identically to one with no params at all for the same
     * endpoint -- the query string must never enter the canonical string.
     */
    public function test_brands_request_with_an_after_cursor_does_not_sign_the_query_string(): void
    {
        $endpoint = '/v2/services/svc-1/brands';

        $headers = $this->authHeaders($endpoint, ['after' => 'cursor-2']);

        // If the old, broken behaviour were still in place, this would compute
        // a signature over "$endpoint?after=cursor-2..." instead, and fail to
        // match -- proving the query string is excluded, not merely that some
        // signature was produced.
        $this->assertSame(
            $this->expectedSignature($endpoint, $headers['g2g-timestamp']),
            $headers['g2g-signature']
        );
    }

    /**
     * The whole point: a page-1 call and a page-N call for the *same*
     * endpoint must produce the same signature for the same timestamp,
     * because the params never affect it. Isolates the actual defect from
     * "some signature was computed" -- proves params are inert.
     */
    public function test_the_signature_is_identical_with_and_without_params_for_the_same_endpoint(): void
    {
        $endpoint = '/v2/services/svc-1/brands';
        $g2g      = app(G2GService::class);
        $method   = new ReflectionMethod($g2g, 'authHeaders');
        $method->setAccessible(true);

        // Two calls made back to back can still land on different millisecond
        // timestamps, so the timestamp itself is pinned by re-signing with
        // each call's own returned timestamp rather than comparing raw
        // signatures against each other.
        $withoutParams = $method->invoke($g2g, $endpoint, []);
        $withParams    = $method->invoke($g2g, $endpoint, ['after' => 'cursor-9']);

        $this->assertSame(
            $this->expectedSignature($endpoint, $withoutParams['g2g-timestamp']),
            $withoutParams['g2g-signature']
        );
        $this->assertSame(
            $this->expectedSignature($endpoint, $withParams['g2g-timestamp']),
            $withParams['g2g-signature']
        );
    }

    /** A second, unrelated params key must not sign either -- not just `after` specifically. */
    public function test_an_arbitrary_params_key_is_also_excluded_from_the_signature(): void
    {
        $endpoint = '/v2/some/endpoint';

        $headers = $this->authHeaders($endpoint, ['some_other_param' => 'value', 'after' => 'x']);

        $this->assertSame(
            $this->expectedSignature($endpoint, $headers['g2g-timestamp']),
            $headers['g2g-signature']
        );
    }
}
