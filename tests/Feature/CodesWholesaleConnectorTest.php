<?php

namespace Tests\Feature;

use App\Models\AdminAlert;
use App\Models\SupplierProductOffer;
use App\Models\Product;
use App\Services\Suppliers\Connectors\CodesWholesaleConnector;
use App\Services\Suppliers\Data\SupplierOrderResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * CodesWholesale — connector and the risk postback listener the plan requires.
 *
 * Everything is faked. The only credential we hold for this supplier is a live
 * one, so no test may reach the real API under any circumstances;
 * preventStrayRequests() enforces that rather than trusting it.
 */
class CodesWholesaleConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const SANDBOX = 'https://sandbox.codeswholesale.com';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();

        config([
            'services.codeswholesale.client_id'       => 'test-client',
            'services.codeswholesale.client_secret'   => 'test-secret',
            'services.codeswholesale.base_url'        => self::SANDBOX,
            'services.codeswholesale.postback_secret' => 'postback-secret',
        ]);
    }

    private function fake(array $routes = []): void
    {
        Http::fake(array_merge([
            self::SANDBOX.'/oauth/token' => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600], 200),
        ], $routes));
    }

    private function item(array $overrides = []): array
    {
        return array_merge([
            'productId'   => 'cw-123',
            'productName' => 'Cyberpunk 2077 Steam Key',
            'productType' => 'game',
            'platform'    => 'Steam',
            'regions'     => ['EU'],
            'currency'    => 'EUR',
            'quantity'    => 25,
            'prices'      => [['value' => 18.50], ['value' => 17.90]],
        ], $overrides);
    }

    private function connector(): CodesWholesaleConnector
    {
        return new CodesWholesaleConnector();
    }

    // ----------------------------------------------------- environment

    /**
     * Sandbox is decided by the URL, not a config flag.
     *
     * The credentials work against both environments, so a flag claiming "sandbox"
     * while the URL points at production would be a lie that costs real money.
     */
    public function test_environment_is_derived_from_the_url_not_a_flag(): void
    {
        $this->assertTrue($this->connector()->isSandbox());

        config([
            'services.codeswholesale.base_url' => 'https://api.codeswholesale.com',
            'services.codeswholesale.sandbox'  => true, // deliberately lying
        ]);

        $this->assertFalse($this->connector()->isSandbox(), 'A flag must not override the actual URL');
    }

    public function test_tokens_are_cached_separately_per_environment(): void
    {
        Http::fake(fn ($request) => Http::response([
            'access_token' => str_contains($request->url(), 'sandbox') ? 'sandbox-token' : 'live-token',
        ], 200));

        $this->assertSame('sandbox-token', $this->connector()->accessToken());

        config(['services.codeswholesale.base_url' => 'https://api.codeswholesale.com']);

        $this->assertSame('live-token', $this->connector()->accessToken(), 'Environments must not share a token');
    }

    public function test_bad_credentials_are_reported_clearly(): void
    {
        Http::fake([self::SANDBOX.'/oauth/token' => Http::response('Unauthorized', 401)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/refused the credentials/');

        $this->connector()->accessToken();
    }

    // -------------------------------------------------- product filters

    /** The plan excludes anything that is not a standalone code. */
    public function test_excluded_product_types_are_filtered_out(): void
    {
        $this->fake([self::SANDBOX.'/v2/products*' => Http::response([
            'items' => [
                $this->item(['productId' => 'keep-1']),
                $this->item(['productId' => 'drop-1', 'productType' => 'dlc']),
                $this->item(['productId' => 'drop-2', 'productType' => 'subscription']),
                $this->item(['productId' => 'drop-3', 'productName' => 'Some Game Add-on Pack']),
                $this->item(['productId' => 'keep-2']),
            ],
            'totalPages' => 1,
        ], 200)]);

        $skus = collect(iterator_to_array($this->connector()->getCatalog()))->pluck('supplierSku')->all();

        $this->assertSame(['keep-1', 'keep-2'], $skus);
    }

    public function test_the_cheapest_price_tier_is_used_as_cost(): void
    {
        $this->fake([self::SANDBOX.'/v2/products*' => Http::response([
            'items' => [$this->item()], 'totalPages' => 1,
        ], 200)]);

        $product = iterator_to_array($this->connector()->getCatalog())[0];

        $this->assertSame(17.90, $product->costPrice);
        $this->assertSame('EUR', $product->currency);
    }

    public function test_zero_quantity_is_treated_as_out_of_stock(): void
    {
        $this->fake([self::SANDBOX.'/v2/products*' => Http::response([
            'items' => [$this->item(['quantity' => 0])], 'totalPages' => 1,
        ], 200)]);

        $this->assertFalse(iterator_to_array($this->connector()->getCatalog())[0]->inStock);
    }

    public function test_a_single_region_is_normalized_and_many_become_global(): void
    {
        $this->fake([self::SANDBOX.'/v2/products*' => Http::response([
            'items' => [
                $this->item(['productId' => 'one', 'regions' => ['UK']]),
                $this->item(['productId' => 'many', 'regions' => ['EU', 'US', 'AU']]),
            ],
            'totalPages' => 1,
        ], 200)]);

        $products = iterator_to_array($this->connector()->getCatalog());

        $this->assertSame('GB', $products[0]->region);
        $this->assertSame('GLOBAL', $products[1]->region);
    }

    public function test_the_catalog_pages_through_to_the_end(): void
    {
        Http::fake([
            self::SANDBOX.'/oauth/token' => Http::response(['access_token' => 'tok-1'], 200),
            self::SANDBOX.'/v2/products*' => Http::sequence()
                ->push(['items' => [$this->item(['productId' => 'p1'])], 'totalPages' => 2], 200)
                ->push(['items' => [$this->item(['productId' => 'p2'])], 'totalPages' => 2], 200),
        ]);

        $this->assertCount(2, iterator_to_array($this->connector()->getCatalog(['size' => 1])));
    }

    // --------------------------------------------------- money safety

    public function test_orders_are_blocked_by_the_live_api_guard(): void
    {
        config(['services.live_guard.supplier_orders' => false]);
        $this->fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/live supplier orders are disabled/');

        $this->connector()->placeOrder('cw-123', 1, 'G2G-1');
    }

    public function test_an_order_is_attempted_exactly_once(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        $attempts = 0;
        Http::fake(function ($request) use (&$attempts) {
            if (str_contains($request->url(), 'oauth/token')) {
                return Http::response(['access_token' => 'tok-1'], 200);
            }
            $attempts++;
            throw new ConnectionException('timed out');
        });

        $result = $this->connector()->placeOrder('cw-123', 1, 'G2G-2');

        $this->assertSame(1, $attempts);
        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
    }

    public function test_a_successful_order_returns_its_codes(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        $this->fake([self::SANDBOX.'/v2/orders' => Http::response([
            'orderId'    => 'CW-ORDER-1',
            'totalPrice' => 17.90,
            'currency'   => 'EUR',
            'products'   => [['codes' => [['code' => 'ABCD-EFGH-IJKL']]]],
        ], 200)]);

        $result = $this->connector()->placeOrder('cw-123', 1, 'G2G-3');

        $this->assertTrue($result->successful());
        $this->assertSame('CW-ORDER-1', $result->reference);
        $this->assertSame(['ABCD-EFGH-IJKL'], $result->deliveredValues());
    }

    // ------------------------------------------------- risk postback

    private function postRisk(array $payload, ?string $secret = 'postback-secret')
    {
        $body      = json_encode($payload);
        $signature = $secret ? hash_hmac('sha256', $body, $secret) : 'bad-signature';

        return $this->call(
            'POST',
            '/api/webhooks/codeswholesale/risk',
            [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CW_SIGNATURE' => $signature, 'HTTP_X_CW_TIMESTAMP' => '1700000000'],
            $body
        );
    }

    private function seedOffer(string $sku): SupplierProductOffer
    {
        $product = Product::create([
            'unified_key' => 'k-'.$sku, 'name' => 'game',
        ]);

        return SupplierProductOffer::create([
            'product_id' => $product->id,
            'supplier_key'       => 'codeswholesale',
            'supplier_sku'       => $sku,
            'cost_price'         => 17.90,
            'cost_price_usd'     => 17.90,
            'currency'           => 'EUR',
        ]);
    }

    /** The plan's requirement: a flagged SKU stops being sold, automatically. */
    public function test_a_risk_notification_pauses_the_affected_offer(): void
    {
        $offer = $this->seedOffer('cw-123');

        $this->postRisk(['productId' => 'cw-123', 'message' => 'Risk level raised to HIGH'])
            ->assertOk();

        $offer->refresh();

        $this->assertTrue($offer->is_paused);
        $this->assertStringContainsString('Risk level raised', $offer->paused_reason);
    }

    /** A paused offer must be invisible to routing. */
    public function test_a_paused_offer_is_no_longer_routable(): void
    {
        $offer = $this->seedOffer('cw-123');
        $this->assertSame(1, SupplierProductOffer::routable()->count());

        $this->postRisk(['productId' => 'cw-123', 'message' => 'flagged'])->assertOk();

        $this->assertSame(0, SupplierProductOffer::routable()->count());
    }

    public function test_a_risk_notification_raises_a_critical_alert(): void
    {
        $this->seedOffer('cw-123');

        $this->postRisk(['productId' => 'cw-123', 'message' => 'flagged'])->assertOk();

        $alert = AdminAlert::where('type', AdminAlert::TYPE_SUPPLIER_RISK)->first();

        $this->assertNotNull($alert);
        $this->assertSame(AdminAlert::SEVERITY_CRITICAL, $alert->severity);
    }

    /** An endpoint that disables products on request must not be open. */
    public function test_an_unsigned_postback_is_rejected(): void
    {
        $offer = $this->seedOffer('cw-123');

        $this->postRisk(['productId' => 'cw-123'], secret: null)->assertStatus(401);

        $this->assertFalse($offer->refresh()->is_paused);
    }

    /** With no secret configured the listener refuses rather than trusting. */
    public function test_postbacks_are_refused_when_no_secret_is_configured(): void
    {
        config(['services.codeswholesale.postback_secret' => '']);
        $offer = $this->seedOffer('cw-123');

        $this->postRisk(['productId' => 'cw-123'])->assertStatus(401);

        $this->assertFalse($offer->refresh()->is_paused);
    }

    /** Repeat deliveries of one risk change must not stack up alerts. */
    public function test_a_duplicate_postback_is_ignored(): void
    {
        $this->seedOffer('cw-123');

        $payload = ['productId' => 'cw-123', 'message' => 'flagged'];
        $this->postRisk($payload)->assertOk();
        $this->postRisk($payload)->assertOk();

        $this->assertSame(1, AdminAlert::where('type', AdminAlert::TYPE_SUPPLIER_RISK)->count());
    }

    public function test_a_postback_without_a_product_id_is_acknowledged_not_errored(): void
    {
        $this->postRisk(['message' => 'something vague'])->assertOk();

        $this->assertSame(0, AdminAlert::count());
    }

    // ------------------------------------------------------- face value (denomination merge)

    /**
     * CodesWholesale's API states no structured denomination either -- the same
     * gap as Keybin, same fix: a title that unambiguously names an amount is read
     * off it, rather than every fixed-value card of a brand collapsing onto the
     * 'VAR' identity slot a null face value falls back to.
     */
    public function test_a_denomination_stated_in_the_title_is_read_as_the_face_value(): void
    {
        $this->fake([self::SANDBOX.'/v2/products*' => Http::response([
            'items' => [$this->item(['productName' => 'Amazon Gift Card 50 EUR'])], 'totalPages' => 1,
        ], 200)]);

        $product = iterator_to_array($this->connector()->getCatalog())[0];

        $this->assertSame(50.0, $product->faceValue);
        $this->assertSame('EUR', $product->faceValueCurrency);
    }

    /** A plain game key title has no amount to state, and must stay null exactly as before. */
    public function test_a_title_with_no_stated_amount_leaves_the_face_value_null(): void
    {
        $this->fake([self::SANDBOX.'/v2/products*' => Http::response([
            'items' => [$this->item(['productName' => 'Cyberpunk 2077 Steam Key'])], 'totalPages' => 1,
        ], 200)]);

        $product = iterator_to_array($this->connector()->getCatalog())[0];

        $this->assertNull($product->faceValue);
        $this->assertNull($product->faceValueCurrency);
    }
}
