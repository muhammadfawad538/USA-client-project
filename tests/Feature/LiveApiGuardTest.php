<?php

namespace Tests\Feature;

use App\Services\G2GService;
use App\Services\LiveApiGuard;
use App\Services\Marketplaces\Connectors\G2AMarketplace;
use App\Services\RelogradeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Proves the development environment cannot transact for real.
 *
 * Http::preventStrayRequests() is the load bearing assertion: it turns any real
 * outbound HTTP call into a test failure, so these tests fail loudly if a guard is
 * ever removed or bypassed.
 */
class LiveApiGuardTest extends TestCase
{
    // The service constructors read their credentials from the settings table.
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_guards_are_disabled_by_default(): void
    {
        $this->assertFalse(LiveApiGuard::suppliersEnabled());
        $this->assertFalse(LiveApiGuard::g2gWritesEnabled());
    }

    public function test_relograde_order_is_blocked(): void
    {
        config(['services.live_guard.supplier_orders' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/live supplier orders are disabled/');

        (new RelogradeService())->createOrder([
            'items'     => [['amount' => 1, 'productSlug' => 'anything']],
            'reference' => 'GUARD-TEST',
        ]);
    }

    public function test_g2g_offer_create_is_blocked(): void
    {
        config(['services.live_guard.g2g_store_writes' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/storefront writes are disabled/');

        (new G2GService())->upsertOffer(['product_id' => 'anything']);
    }

    public function test_g2g_offer_delete_is_blocked(): void
    {
        config(['services.live_guard.g2g_store_writes' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/storefront writes are disabled/');

        (new G2GService())->deleteOffer('some-offer-id');
    }

    /** The guard must gate on config, not block unconditionally. */
    public function test_guard_opens_when_explicitly_enabled(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        $this->assertTrue(LiveApiGuard::suppliersEnabled());

        // Fake the endpoint so this verifies the guard lets the call through
        // without an actual request leaving the machine.
        Http::fake(['*' => Http::response(['trx' => 'FAKE'], 200)]);

        $result = (new RelogradeService())->createOrder([
            'items'     => [['amount' => 1, 'productSlug' => 'anything']],
            'reference' => 'GUARD-TEST',
        ]);

        $this->assertTrue($result['success']);
    }

    // --------------------------------------------------- G2A sandbox trust

    private function configureG2A(string $baseUrl, bool $writesEnabled): void
    {
        config([
            'services.live_guard.g2a_store_writes' => $writesEnabled,
            'services.g2a.base_url'                => $baseUrl,
            'services.g2a.api_hash'                => 'test-hash',
            'services.g2a.api_secret'              => 'test-secret',
        ]);
    }

    /** The one host this is allowed to auto-trust: exactly https://sandboxapi.g2a.com. */
    public function test_g2a_offer_create_is_allowed_against_the_exact_sandbox_host_without_the_switch(): void
    {
        $this->configureG2A('https://sandboxapi.g2a.com', writesEnabled: false);

        Http::fake([
            'sandboxapi.g2a.com/oauth/token'     => Http::response(['access_token' => 'tok', 'expires_in' => 300]),
            'sandboxapi.g2a.com/v3/sales/offers' => Http::response(['data' => ['offerId' => 'off-1']], 200),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);

        $this->assertTrue($result['success']);
    }

    public function test_g2a_offer_create_is_blocked_against_the_live_host_by_default(): void
    {
        $this->configureG2A('https://api.g2a.com', writesEnabled: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/G2A writes are disabled/');

        (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);
    }

    public function test_g2a_offer_create_against_the_live_host_is_allowed_only_with_the_explicit_switch(): void
    {
        $this->configureG2A('https://api.g2a.com', writesEnabled: true);

        Http::fake([
            'api.g2a.com/oauth/token'     => Http::response(['access_token' => 'tok', 'expires_in' => 300]),
            'api.g2a.com/v3/sales/offers' => Http::response(['data' => ['offerId' => 'off-1']], 200),
        ]);

        $result = (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);

        $this->assertTrue($result['success']);
    }

    /** A host merely named like a sandbox must never be trusted on a substring match. */
    public function test_g2a_offer_create_is_blocked_against_a_lookalike_sandbox_host(): void
    {
        $this->configureG2A('https://sandboxapi.g2a.com.evil.example', writesEnabled: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/G2A writes are disabled/');

        (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);
    }

    /** A second lookalike shape: the trusted host as a prefix rather than a suffix. */
    public function test_g2a_offer_create_is_blocked_against_a_lookalike_host_with_the_trusted_name_as_a_prefix(): void
    {
        $this->configureG2A('https://evil-sandboxapi.g2a.com', writesEnabled: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/G2A writes are disabled/');

        (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);
    }

    /** The correct hostname over plain http must not be trusted -- scheme matters, not just the host. */
    public function test_g2a_offer_create_is_blocked_against_the_sandbox_host_over_plain_http(): void
    {
        $this->configureG2A('http://sandboxapi.g2a.com', writesEnabled: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/G2A writes are disabled/');

        (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);
    }

    /** A malformed URL must fail closed, not fall back to anything permissive. */
    public function test_g2a_offer_create_is_blocked_against_a_malformed_base_url(): void
    {
        $this->configureG2A('not a url://::', writesEnabled: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/G2A writes are disabled/');

        (new G2AMarketplace())->createOffer(['product_id' => '1', 'price' => 1.00]);
    }
}
