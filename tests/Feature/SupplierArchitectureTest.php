<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Models\SupplierProductOffer;
use App\Models\Product;
use App\Services\Suppliers\Connectors\RelogradeConnector;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Exceptions\SupplierNotConfiguredException;
use App\Services\Suppliers\Exceptions\SupplierRateLimitException;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The shared supplier architecture from plan Phase 2a Step 3.
 *
 * These assert the safety properties every future connector inherits, so a new
 * supplier cannot quietly reintroduce a retried purchase or an unguarded order.
 */
class SupplierArchitectureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        Settings::create(['key' => 'relograde_api_key', 'value' => 'test-key']);
        Settings::create(['key' => 'relograde_api_url', 'value' => 'https://relograde.test/api']);
    }

    // ------------------------------------------------------------- registry

    public function test_registry_exposes_registered_connectors(): void
    {
        $registry = app(SupplierRegistry::class);

        $this->assertContains('relograde', $registry->keys());
        $this->assertInstanceOf(SupplierConnector::class, $registry->get('relograde'));
    }

    public function test_registry_rejects_an_unknown_supplier_by_name(): void
    {
        $this->expectException(\App\Services\Suppliers\Exceptions\SupplierException::class);

        app(SupplierRegistry::class)->get('not-a-supplier');
    }

    /** Unconfigured suppliers must be skippable, so syncs do not die partway. */
    public function test_registry_separates_configured_from_registered(): void
    {
        $registry = app(SupplierRegistry::class);
        $this->assertArrayHasKey('relograde', $registry->configured());

        Settings::where('key', 'relograde_api_key')->update(['value' => '']);
        config(['services.relograde.api_key' => null]);

        $this->assertArrayNotHasKey('relograde', (new SupplierRegistry([new RelogradeConnector()]))->configured());
    }

    public function test_unconfigured_connector_throws_rather_than_calling_out(): void
    {
        Settings::where('key', 'relograde_api_key')->update(['value' => '']);
        config(['services.relograde.api_key' => null]);

        $this->expectException(SupplierNotConfiguredException::class);

        (new RelogradeConnector())->checkBalance();
    }

    // ------------------------------------------------------- money safety

    /** Purchases are blocked unless the live-order guard is explicitly open. */
    public function test_place_order_is_blocked_by_the_live_api_guard(): void
    {
        config(['services.live_guard.supplier_orders' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/live supplier orders are disabled/');

        (new RelogradeConnector())->placeOrder('some-slug', 1, 'G2G-TEST-1');
    }

    /**
     * The central guarantee of the base class: a purchase is never retried. A
     * request that reaches the supplier and times out on the way back looks the
     * same as one that never arrived, and repeating it buys twice.
     */
    public function test_place_order_is_never_retried(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new \Illuminate\Http\Client\ConnectionException('timed out');
        });

        $result = (new RelogradeConnector())->placeOrder('some-slug', 1, 'G2G-TEST-2', ['currency' => 'eur']);

        $this->assertSame(1, $attempts, 'A purchase must be attempted exactly once');
        $this->assertTrue($result->needsReconciliation());
    }

    /** A timeout is "unknown", not "failed" — the distinction blocks auto-retry. */
    public function test_timeout_is_reported_as_unknown_not_failed(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'));

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-TEST-3', ['currency' => 'eur']);

        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
        $this->assertFalse($result->successful());
        $this->assertTrue($result->needsReconciliation());
    }

    /** A supplier that answers and declines did not spend anything. */
    public function test_rejected_order_is_failed_and_needs_no_reconciliation(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake(['*' => Http::response(['message' => 'out of stock'], 400)]);

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-TEST-4', ['currency' => 'eur']);

        $this->assertSame(SupplierOrderResult::STATUS_FAILED, $result->status);
        $this->assertFalse($result->needsReconciliation());
        $this->assertSame('out of stock', $result->error);
    }

    public function test_successful_order_returns_reference_and_codes(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake(['*' => Http::response([
            'trx'   => 'RELO-123',
            'items' => [['codes' => [['code' => 'ABC-DEF']]]],
        ], 200)]);

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-TEST-5', ['currency' => 'eur']);

        $this->assertTrue($result->successful());
        $this->assertSame('RELO-123', $result->reference);
        $this->assertSame(['ABC-DEF'], $result->deliveredValues());
    }

    // --------------------------------------------- create-then-resolve (v1.03)

    /**
     * Relograde's own v1.03 docs, confirmed directly: placing an order is two
     * calls, not one. Create locks pricing without charging; nothing before
     * this was fixed ever called the second step, so every order sat
     * created-but-unconfirmed until someone confirmed it by hand on
     * Relograde's own site -- the client's own diagnosis of a stuck,
     * expired G2G delivery.
     */
    public function test_a_successful_purchase_calls_create_then_resolve_in_order(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        $calls = [];
        Http::fake(function ($request) use (&$calls) {
            $calls[] = [$request->method(), (string) $request->url()];

            return str_contains($request->url(), '/order/resolve/')
                ? Http::response(['trx' => 'RELO-123', 'totalPrice' => 4.50, 'items' => [['codes' => ['RESOLVED-CODE']]]], 200)
                : Http::response(['trx' => 'RELO-123', 'totalPrice' => 4.50], 200);
        });

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-RESOLVE-1', ['currency' => 'eur']);

        $this->assertCount(2, $calls, 'Exactly Create, then Resolve -- nothing more, nothing less');
        $this->assertSame('POST', $calls[0][0]);
        $this->assertStringEndsWith('/order', $calls[0][1]);
        $this->assertSame('PATCH', $calls[1][0]);
        $this->assertStringEndsWith('/order/resolve/RELO-123', $calls[1][1]);

        $this->assertTrue($result->successful());
        $this->assertSame(['RESOLVED-CODE'], $result->deliveredValues());
    }

    /** Deliveries come from Resolve's own response, never from Create's. */
    public function test_deliveries_are_read_from_resolve_not_from_create(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake([
            '*/order/resolve/*' => Http::response(['trx' => 'RELO-9', 'items' => [['codes' => ['REAL-CODE']]]], 200),
            '*' => Http::response(['trx' => 'RELO-9', 'items' => [['codes' => ['SHOULD-NOT-BE-USED']]]], 200),
        ]);

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-RESOLVE-2', ['currency' => 'eur']);

        $this->assertSame(['REAL-CODE'], $result->deliveredValues());
    }

    /**
     * Create succeeded -- a real order now exists at Relograde -- but Resolve
     * never answered. Never assumed cancelled, never assumed expired: a human
     * has to look, same as a Create-call timeout already does.
     */
    public function test_a_resolve_timeout_is_unknown_not_failed(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/order/resolve/')) {
                throw new \Illuminate\Http\Client\ConnectionException('timed out');
            }

            return Http::response(['trx' => 'RELO-TIMEOUT'], 200);
        });

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-RESOLVE-3', ['currency' => 'eur']);

        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
        $this->assertTrue($result->needsReconciliation());
        $this->assertStringContainsString('RELO-TIMEOUT', $result->error);
    }

    /**
     * Resolve's documented 20-30s auto-cancel (or any other refusal) is not
     * treated as a clean "nothing was charged" the way Create's own refusal
     * is -- Create already locked a real order by this point, so the true
     * outcome is unknown, not safely nothing.
     */
    public function test_a_resolve_refusal_is_unknown_not_failed(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake([
            '*/order/resolve/*' => Http::response(['message' => 'auto-cancelled after 30s'], 409),
            '*' => Http::response(['trx' => 'RELO-CANCEL'], 200),
        ]);

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-RESOLVE-4', ['currency' => 'eur']);

        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
        $this->assertTrue($result->needsReconciliation());
        $this->assertStringContainsString('RELO-CANCEL', $result->error);
        $this->assertStringContainsString('auto-cancelled after 30s', $result->error);
    }

    /** A Create response with no trx at all cannot be resolved -- never guessed at. */
    public function test_a_create_response_with_no_trx_is_unknown(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake(['*' => Http::response(['totalPrice' => 4.50], 200)]);

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-RESOLVE-5', ['currency' => 'eur']);

        $this->assertSame(SupplierOrderResult::STATUS_UNKNOWN, $result->status);
        $this->assertTrue($result->needsReconciliation());
    }

    // ---------------------------------------------------------- throttling

    /** Back-pressure is applied by us before the supplier starts rejecting. */
    public function test_requests_are_throttled_before_the_limit_is_hit(): void
    {
        Http::fake(['*' => Http::response([], 200)]);

        // 7 per minute, of which 5 are reserved for purchases — so reads get 2.
        // See OrderThroughputTest for why syncs back off before orders do.
        $connector = new class extends RelogradeConnector {
            protected int $requestsPerMinute = 7;
        };

        $connector->checkBalance();
        $connector->checkBalance();

        $this->expectException(SupplierRateLimitException::class);
        $connector->checkBalance();
    }

    // ------------------------------------------------- resilience of reads

    /**
     * A supplier being down must not take the sync with it, and must not modify
     * existing product data — the plan is explicit about both.
     */
    public function test_read_failure_returns_empty_rather_than_throwing(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));

        $this->assertSame([], (new RelogradeConnector())->checkBalance());
    }

    public function test_balances_are_normalized(): void
    {
        Http::fake(['*' => Http::response([
            ['currency' => 'eur', 'totalAmount' => '250.50', 'state' => 'sandbox'],
        ], 200)]);

        $balances = (new RelogradeConnector())->checkBalance();

        $this->assertCount(1, $balances);
        $this->assertSame('EUR', $balances[0]->currency);
        $this->assertSame(250.50, $balances[0]->amount);
        $this->assertTrue($balances[0]->sandbox);
        $this->assertTrue($balances[0]->covers(100.0));
        $this->assertFalse($balances[0]->covers(300.0));
    }

    // ------------------------------------------------------ unified schema

    /** The same product from two suppliers must resolve to one unified row. */
    public function test_unified_key_is_stable_across_suppliers(): void
    {
        $a = Product::keyFor('amazon', 'GB', null, 50.0, 'GBP');
        $b = Product::keyFor('amazon', 'GB', null, 50.0, 'gbp');

        $this->assertSame($a, $b);
    }

    public function test_different_denominations_are_different_products(): void
    {
        $this->assertNotSame(
            Product::keyFor('amazon', 'GB', null, 10.0, 'GBP'),
            Product::keyFor('amazon', 'GB', null, 50.0, 'GBP')
        );
    }

    /**
     * The routing query from plan Step 5: cheapest in-stock, unpaused offer.
     */
    public function test_routable_scope_excludes_out_of_stock_and_paused_offers(): void
    {
        $product = Product::create([
            'unified_key'             => Product::keyFor('amazon', 'GB', null, 50.0, 'GBP'),
            'name' => 'amazon',
            'brand_slug' => 'amazon',
            'region_code' => 'GB',
        ]);

        $base = ['product_id' => $product->id, 'currency' => 'USD'];

        SupplierProductOffer::create($base + ['supplier_key' => 'cheap-but-paused', 'supplier_sku' => 'a', 'cost_price' => 10, 'cost_price_usd' => 10, 'is_paused' => true]);
        SupplierProductOffer::create($base + ['supplier_key' => 'cheap-no-stock', 'supplier_sku' => 'b', 'cost_price' => 11, 'cost_price_usd' => 11, 'stock_available' => false]);
        SupplierProductOffer::create($base + ['supplier_key' => 'usable', 'supplier_sku' => 'c', 'cost_price' => 15, 'cost_price_usd' => 15]);
        SupplierProductOffer::create($base + ['supplier_key' => 'pricier', 'supplier_sku' => 'd', 'cost_price' => 20, 'cost_price_usd' => 20]);

        $cheapest = SupplierProductOffer::routable()
            ->where('product_id', $product->id)
            ->orderBy('cost_price_usd')
            ->first();

        $this->assertSame('usable', $cheapest->supplier_key);
    }

    /** One supplier lists a given SKU once — enforced by the database. */
    public function test_supplier_sku_is_unique_per_supplier(): void
    {
        $product = Product::create([
            'unified_key'             => 'k',
            'name' => 'n',
        ]);

        $row = ['product_id' => $product->id, 'supplier_key' => 's', 'supplier_sku' => 'dup', 'cost_price' => 1, 'currency' => 'USD'];

        SupplierProductOffer::create($row);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        SupplierProductOffer::create($row);
    }

    public function test_idempotency_key_ties_a_purchase_to_its_order(): void
    {
        $this->assertSame(
            'G2G-ORDER-99',
            \App\Services\Suppliers\AbstractSupplierConnector::idempotencyKeyFor('g2g', 'ORDER-99')
        );
    }

    /**
     * A title must survive normalisation intact.
     *
     * The platform and region are stripped from a name because suppliers append
     * them, but stripping them as raw substrings removes those letters wherever
     * they appear: a region of "DE" turned "BitDefender" into "bit fen r". A
     * mangled title is not an identity, and two different products can mangle
     * their way into the same one.
     */
    #[DataProvider('titlesThatMustSurvive')]
    public function test_normalising_a_title_does_not_eat_the_words(string $name, ?string $platform, ?string $region, string $expected): void
    {
        $this->assertSame($expected, Product::normaliseTitle($name, $platform, $region));
    }

    public static function titlesThatMustSurvive(): array
    {
        return [
            'region letters inside a word' => ['BitDefender 11.89 USD', null, 'DE', 'bitdefender 11 89 usd'],
            'platform letters inside a word' => ['Steamworld Dig', 'STEAM', 'GLOBAL', 'steamworld dig'],
            'suffix really is stripped' => ['Cities: Skylines Steam Key GLOBAL', 'STEAM', 'GLOBAL', 'cities skylines'],
            'two phrasings agree' => ['Cities: Skylines (PC) - Steam Key - GLOBAL', 'STEAM', 'GLOBAL', 'cities skylines'],
            'editions are kept apart' => ['Cities: Skylines Deluxe Edition', 'STEAM', 'GLOBAL', 'cities skylines deluxe edition'],

            // Suppliers disagree on whether they append the code or the name, and
            // both have to reduce to the same identity.
            'region spelled out'  => ['NBA 2K18 Steam Key EUROPE', 'STEAM', 'EU', 'nba 2k18'],
            'region as a code'    => ['NBA 2K18 - Steam Key - EU', 'STEAM', 'EU', 'nba 2k18'],

            // Countries are ordinary words. Stripping one wherever it appeared turned
            // "Turkey Hunting" into "hunting", and a destroyed title is worse than a
            // duplicated one, so the name only goes when a supplier appended it.
            'a country in the title' => ['Turkey Hunting Steam Key TR', 'STEAM', 'TR', 'turkey hunting'],
            'a country in a word'    => ['Euro Truck Simulator 2 Steam Key EUROPE', 'STEAM', 'EU', 'euro truck simulator 2'],
        ];
    }
}
