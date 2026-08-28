<?php

namespace Tests\Feature;

use App\Services\G2GService;
use App\Services\LiveApiGuard;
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
}
