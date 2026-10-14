<?php

namespace Tests\Feature;

use App\Services\Suppliers\Connectors\ReloadlyConnector;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Exceptions\SupplierNotConfiguredException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Reloadly — first of the five suppliers from plan Step 4.
 *
 * Every outbound call is faked; Http::preventStrayRequests() turns any real
 * request into a failure, so these can never reach the sandbox or anything else.
 */
class ReloadlyConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH = 'https://auth.reloadly.com/oauth/token';
    private const API  = 'https://giftcards-sandbox.reloadly.com';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();

        config([
            'services.reloadly.client_id'     => 'test-client',
            'services.reloadly.client_secret' => 'test-secret',
            'services.reloadly.base_url'      => self::API,
            'services.reloadly.auth_url'      => self::AUTH,
            'services.reloadly.sandbox'       => true,
        ]);
    }

    private function fake(array $routes = []): void
    {
        Http::fake(array_merge([
            self::AUTH => Http::response(['access_token' => 'tok-123', 'expires_in' => 3600], 200),
        ], $routes));
    }

    /** A Reloadly catalog entry, shaped like the real API returns. */
    private function catalogItem(array $overrides = []): array
    {
        return array_merge([
            'productId'                   => 16628,
            'productName'                 => 'Netflix Poland',
            'global'                      => false,
            'senderFee'                   => 0,
            'discountPercentage'          => 0,
            'denominationType'            => 'FIXED',
            'recipientCurrencyCode'       => 'PLN',
            'senderCurrencyCode'          => 'USD',
            'fixedRecipientDenominations' => [60, 80, 120],
            'fixedSenderDenominations'    => [16.12, 21.50, 32.25],
            'minRecipientDenomination'    => null,
            'maxRecipientDenomination'    => null,
            'minSenderDenomination'       => null,
            'maxSenderDenomination'       => null,
            'country'                     => ['isoName' => 'PL'],
            'brand'                       => ['brandName' => 'Netflix'],
        ], $overrides);
    }

    private function connector(): ReloadlyConnector
    {
        return new ReloadlyConnector();
    }

    // ------------------------------------------------------------- auth

    public function test_it_authenticates_and_caches_the_token(): void
    {
        $this->fake([self::API.'/accounts/balance' => Http::response(['balance' => 100, 'currencyCode' => 'USD'], 200)]);

        $connector = $this->connector();
        $connector->checkBalance();
        $connector->checkBalance();

        // Two balance calls, but the token is only fetched once.
        Http::assertSentCount(3);
    }

    public function test_bad_credentials_are_reported_clearly(): void
    {
        Http::fake([self::AUTH => Http::response(['error' => 'access_denied'], 401)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/refused the credentials/');

        $this->connector()->accessToken();
    }

    public function test_it_refuses_to_run_without_credentials(): void
    {
        config(['services.reloadly.client_id' => null, 'services.reloadly.client_secret' => null]);

        $this->assertFalse($this->connector()->isConfigured());
        $this->expectException(SupplierNotConfiguredException::class);

        $this->connector()->accessToken();
    }

    /**
     * Tokens are cached per client id, so sandbox and live credentials can never be
     * handed each other's token.
     *
     * A single callback fake, keyed on the credentials in the request, because
     * repeat calls to Http::fake() merge rather than replace — the first matching
     * stub keeps winning.
     */
    public function test_switching_credentials_does_not_reuse_a_token(): void
    {
        Http::fake(fn ($request) => Http::response([
            'access_token' => 'tok-for-'.($request['client_id'] ?? 'none'),
        ], 200));

        $this->assertSame('tok-for-test-client', $this->connector()->accessToken());

        config(['services.reloadly.client_id' => 'different-client']);

        $this->assertSame('tok-for-different-client', $this->connector()->accessToken());
    }

    // -------------------------------------------------------- costing

    /**
     * The bug this caught against the live sandbox.
     *
     * Reloadly quotes recipient denominations (what the customer receives) and
     * sender denominations (what we are charged) separately. Reading the recipient
     * figure as our cost priced a 60 PLN card at 60 USD instead of 16.12 — roughly
     * four times over.
     */
    public function test_cost_comes_from_the_sender_price_not_the_recipient_value(): void
    {
        $this->fake([self::API.'/products*' => Http::response(['content' => [$this->catalogItem()], 'last' => true], 200)]);

        $product = iterator_to_array($this->connector()->getCatalog())[0];

        $this->assertSame(16.12, $product->costPrice, 'Cost is what Reloadly charges us');
        $this->assertSame('USD', $product->currency);
        $this->assertSame(60.0, $product->faceValue, 'Face value is what the customer receives');
        $this->assertSame('PLN', $product->faceValueCurrency);
    }

    public function test_the_reseller_discount_reduces_the_cost(): void
    {
        $this->fake([self::API.'/products*' => Http::response([
            'content' => [$this->catalogItem(['discountPercentage' => 10])], 'last' => true,
        ], 200)]);

        $product = iterator_to_array($this->connector()->getCatalog())[0];

        // 16.12 less 10% = 14.508
        $this->assertEqualsWithDelta(14.508, $product->costPrice, 0.001);
    }

    public function test_the_sender_fee_is_added_to_the_cost(): void
    {
        $this->fake([self::API.'/products*' => Http::response([
            'content' => [$this->catalogItem(['senderFee' => 1.50])], 'last' => true,
        ], 200)]);

        $product = iterator_to_array($this->connector()->getCatalog())[0];

        $this->assertSame(17.62, $product->costPrice);
    }

    /** Variable products carry a range instead of a denomination list. */
    public function test_a_variable_product_falls_back_to_the_minimum(): void
    {
        $this->fake([self::API.'/products*' => Http::response(['content' => [$this->catalogItem([
            'denominationType'            => 'RANGE',
            'fixedSenderDenominations'    => [],
            'fixedRecipientDenominations' => [],
            'minSenderDenomination'       => 5.25,
            'minRecipientDenomination'    => 20.0,
        ])], 'last' => true], 200)]);

        $product = iterator_to_array($this->connector()->getCatalog())[0];

        $this->assertSame(5.25, $product->costPrice);
        $this->assertSame(20.0, $product->faceValue);
    }

    // --------------------------------------------------------- regions

    public function test_region_comes_from_the_product_country(): void
    {
        $this->fake([self::API.'/products*' => Http::response(['content' => [$this->catalogItem()], 'last' => true], 200)]);

        $this->assertSame('PL', iterator_to_array($this->connector()->getCatalog())[0]->region);
    }

    public function test_a_global_product_is_marked_global(): void
    {
        $this->fake([self::API.'/products*' => Http::response(['content' => [
            $this->catalogItem(['global' => true, 'country' => ['isoName' => 'US']]),
        ], 'last' => true], 200)]);

        $this->assertSame('GLOBAL', iterator_to_array($this->connector()->getCatalog())[0]->region);
    }

    /** UK folds to GB, matching the codes used on the G2G side. */
    public function test_country_codes_are_normalized(): void
    {
        $this->fake([self::API.'/products*' => Http::response(['content' => [
            $this->catalogItem(['country' => ['isoName' => 'UK']]),
        ], 'last' => true], 200)]);

        $this->assertSame('GB', iterator_to_array($this->connector()->getCatalog())[0]->region);
    }

    // ------------------------------------------------------ pagination

    public function test_the_catalog_pages_until_the_last_page(): void
    {
        Http::fake([
            self::AUTH => Http::response(['access_token' => 'tok-123'], 200),
            self::API.'/products*' => Http::sequence()
                ->push(['content' => [$this->catalogItem(['productId' => 1])], 'last' => false], 200)
                ->push(['content' => [$this->catalogItem(['productId' => 2])], 'last' => true], 200),
        ]);

        $products = iterator_to_array($this->connector()->getCatalog(['size' => 1]));

        $this->assertCount(2, $products);
        $this->assertSame('1', $products[0]->supplierSku);
        $this->assertSame('2', $products[1]->supplierSku);
    }

    /** A supplier being down must not take the sync with it. */
    public function test_a_failed_catalog_call_yields_nothing_rather_than_throwing(): void
    {
        $this->fake([self::API.'/products*' => fn () => throw new ConnectionException('down')]);

        $this->assertSame([], iterator_to_array($this->connector()->getCatalog()));
    }

    // --------------------------------------------------- money safety

    public function test_orders_are_blocked_by_the_live_api_guard(): void
    {
        config(['services.live_guard.supplier_orders' => false]);
        $this->fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/live supplier orders are disabled/');

        $this->connector()->placeOrder('16628', 1, 'G2G-1');
    }

    /** The rule inherited from the base class: a purchase is never retried. */
    public function test_an_order_is_attempted_exactly_once(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        $attempts = 0;
        Http::fake(function ($request) use (&$attempts) {
            if (str_contains($request->url(), 'oauth/token')) {
                return Http::response(['access_token' => 'tok-123'], 200);
            }
            $attempts++;
            throw new ConnectionException('timed out');
        });

        $result = $this->connector()->placeOrder('16628', 1, 'G2G-2');

        $this->assertSame(1, $attempts);
        $this->assertTrue($result->needsReconciliation());
    }

    public function test_a_timeout_is_unknown_rather_than_failed(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        $this->fake([self::API.'/orders' => fn () => throw new ConnectionException('timed out')]);

        $result = $this->connector()->placeOrder('16628', 1, 'G2G-3');

        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
    }

    public function test_a_rejection_is_failed_and_needs_no_reconciliation(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        $this->fake([self::API.'/orders' => Http::response(['message' => 'insufficient balance'], 400)]);

        $result = $this->connector()->placeOrder('16628', 1, 'G2G-4');

        $this->assertSame(SupplierOrderResult::STATUS_FAILED, $result->status);
        $this->assertFalse($result->needsReconciliation());
        $this->assertSame('insufficient balance', $result->error);
    }

    public function test_a_successful_order_returns_its_reference(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        $this->fake([self::API.'/orders' => Http::response([
            'transactionId' => 987654,
            'amount'        => 16.12,
            'currencyCode'  => 'USD',
        ], 200)]);

        $result = $this->connector()->placeOrder('16628', 1, 'G2G-5');

        $this->assertTrue($result->successful());
        $this->assertSame('987654', $result->reference);
        $this->assertSame(16.12, $result->chargedAmount);
    }

    /** The marketplace order id travels with the purchase, so it can be traced. */
    public function test_the_order_carries_our_identifier(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        $this->fake([self::API.'/orders' => Http::response(['transactionId' => 1], 200)]);

        $this->connector()->placeOrder('16628', 2, 'G2G-TRACE-9');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/orders')
                && ($request['customIdentifier'] ?? null) === 'G2G-TRACE-9'
                && ($request['quantity'] ?? null) === 2;
        });
    }

    // -------------------------------------------------------- balance

    public function test_the_balance_is_normalized_and_flagged_as_sandbox(): void
    {
        $this->fake([self::API.'/accounts/balance' => Http::response([
            'balance' => 1000.0, 'currencyCode' => 'usd',
        ], 200)]);

        $balances = $this->connector()->checkBalance();

        $this->assertCount(1, $balances);
        $this->assertSame('USD', $balances[0]->currency);
        $this->assertSame(1000.0, $balances[0]->amount);
        $this->assertTrue($balances[0]->sandbox, 'Sandbox money must never look like real money');
    }

    public function test_it_knows_it_is_pointed_at_the_sandbox(): void
    {
        $this->assertTrue($this->connector()->isSandbox());

        config(['services.reloadly.sandbox' => false, 'services.reloadly.base_url' => 'https://giftcards.reloadly.com']);
        $this->assertFalse($this->connector()->isSandbox());
    }

    /**
     * The flag and the base URL are two independent settings with nothing
     * enforcing agreement between them. When they disagree, this must not
     * guess in either direction -- a stale flag left over after only the
     * base URL was changed (or vice versa) is exactly the real-world shape
     * this guards against.
     */
    public function test_a_conflicting_flag_and_base_url_is_reported_as_unknown(): void
    {
        // Flag still says sandbox, but the base URL was switched to the live host.
        config(['services.reloadly.sandbox' => true, 'services.reloadly.base_url' => 'https://giftcards.reloadly.com']);
        $this->assertNull($this->connector()->isSandbox());

        // Flag says live, but the base URL is still the sandbox host.
        config(['services.reloadly.sandbox' => false, 'services.reloadly.base_url' => 'https://giftcards-sandbox.reloadly.com']);
        $this->assertNull($this->connector()->isSandbox());
    }

    /** An unknown (conflicting) environment must never be reported as sandbox money. */
    public function test_check_balance_does_not_label_a_conflicting_environment_as_sandbox(): void
    {
        config(['services.reloadly.sandbox' => true, 'services.reloadly.base_url' => 'https://giftcards.reloadly.com']);

        $this->fake(['https://giftcards.reloadly.com/accounts/balance' => Http::response([
            'balance' => 500.0, 'currencyCode' => 'usd',
        ], 200)]);

        $balances = $this->connector()->checkBalance();

        $this->assertNull($this->connector()->isSandbox());
        $this->assertCount(1, $balances);
        $this->assertFalse($balances[0]->sandbox, 'An unknown environment must not be labelled sandbox money');
    }
}
