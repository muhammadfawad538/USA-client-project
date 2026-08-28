<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Services\Suppliers\Connectors\RelogradeConnector;
use App\Services\Suppliers\Exceptions\SupplierRateLimitException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A catalogue sync must never stop a paid order from being fulfilled.
 *
 * The client asked on 10 Aug whether syncing ~50k products would cause delayed
 * orders. It would have: a supplier's rate limit is one budget per account, and a
 * sync running flat out consumed the whole minute — so the next customer order,
 * already paid for on the marketplace, was refused by our own throttle before it
 * ever reached the supplier.
 *
 * Reads now stop short and leave the remainder for purchases. Syncs resume where
 * they left off; a customer waiting on a code cannot.
 */
class OrderThroughputTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['trx' => 'RELO-1'], 200)]);

        Settings::create(['key' => 'relograde_api_key', 'value' => 'test-key']);
        Settings::create(['key' => 'relograde_api_url', 'value' => 'https://relograde.test/api']);

        config(['services.live_guard.supplier_orders' => true]);
    }

    /** A connector with a small, easy-to-exhaust budget. */
    private function connector(int $perMinute = 8): RelogradeConnector
    {
        return new class($perMinute) extends RelogradeConnector
        {
            public function __construct(private int $limit)
            {
                $this->requestsPerMinute = $this->limit;
            }

            public function readBudget(): int
            {
                return $this->readCeiling();
            }

            public function reserved(): int
            {
                return $this->orderReserve();
            }
        };
    }

    /** Reads stop before the account's limit, not at it. */
    public function test_reads_leave_headroom(): void
    {
        $connector = $this->connector(perMinute: 40);

        $this->assertSame(10, $connector->reserved());
        $this->assertSame(30, $connector->readBudget());
    }

    /** Even a tiny limit keeps room to buy. */
    public function test_a_small_limit_still_reserves_room_for_orders(): void
    {
        $connector = $this->connector(perMinute: 6);

        $this->assertSame(5, $connector->reserved());
        $this->assertGreaterThanOrEqual(1, $connector->readBudget());
    }

    /**
     * The point of the whole thing: a sync that has used up its share must not stop
     * an order going through.
     */
    public function test_an_order_still_goes_through_after_reads_are_exhausted(): void
    {
        $connector = $this->connector(perMinute: 8);

        // Run reads until the sync's own ceiling refuses them.
        $reads = 0;
        try {
            while ($reads < 50) {
                $connector->checkBalance();
                $reads++;
            }
        } catch (SupplierRateLimitException) {
            // Expected: the sync backs off.
        }

        $this->assertLessThan(8, $reads, 'Reads must stop short of the account limit');

        $result = $connector->placeOrder('slug', 1, 'ORDER-AFTER-SYNC', ['currency' => 'eur']);

        $this->assertTrue($result->successful(), 'A paid order must not be refused by our own throttle');
    }

    /** Reads back off on their own ceiling rather than running to the account limit. */
    public function test_reads_are_refused_at_their_own_ceiling(): void
    {
        $connector = $this->connector(perMinute: 8);

        // checkBalance() swallows read failures by design, so the throttle is
        // exercised through the client directly.
        for ($i = 0; $i < $connector->readBudget(); $i++) {
            $connector->checkBalance();
        }

        $this->expectException(SupplierRateLimitException::class);

        $connector->getProductById('anything');
    }

    /**
     * The reserve is finite — orders cannot exceed the supplier's real limit.
     *
     * Past it the throttle raises rather than returning a result, which is the
     * right shape: the request never left the machine, so this is not an
     * indeterminate purchase needing reconciliation, and the caller can retry it
     * safely once the minute rolls over.
     */
    public function test_orders_still_respect_the_account_limit(): void
    {
        $connector = $this->connector(perMinute: 6);

        for ($i = 0; $i < 6; $i++) {
            $connector->placeOrder('slug', 1, 'ORDER-'.$i, ['currency' => 'eur']);
        }

        $this->expectException(SupplierRateLimitException::class);

        $connector->placeOrder('slug', 1, 'ORDER-OVER', ['currency' => 'eur']);
    }
}
