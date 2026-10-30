<?php

namespace Tests\Unit;

use App\Models\MarketplaceOrder;
use App\Services\OverdueService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OverdueServiceTest extends TestCase
{
    use RefreshDatabase;

    protected $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixedNow = Carbon::now();
        Carbon::setTestNow($this->fixedNow);
        $this->service = new OverdueService();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createOrder(array $attributes): MarketplaceOrder
    {
        $defaults = [
            'marketplace' => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id' => 'ORD-' . strtoupper(bin2hex(random_bytes(4))),
            'order_status' => 'paid',
            'amount' => 60.00,
            'unit_price' => 60.00,
            'purchased_qty' => 1,
            'currency' => 'EUR',
            'checkout_currency' => 'EUR',
            'product_id' => 'probe-product',
        ];

        $attrs = array_merge($defaults, $attributes);

        $order = MarketplaceOrder::create($attrs);

        // fulfillment_* columns are not fillable - must use forceFill
        $fulfillmentAttrs = array_intersect_key($attributes, array_flip([
            'fulfillment_status',
            'fulfillment_error',
            'fulfillment_hold_code',
            'fulfillment_held_at',
            'fulfillment_supplier',
            'fulfillment_reference',
            'fulfillment_claimed_at',
            'api_created_at',
        ]));

        if ($fulfillmentAttrs) {
            $order->forceFill($fulfillmentAttrs)->save();
        }

        return $order;
    }

    // Test 1: held with fulfillment_held_at exactly at limit → overdue
    public function test_held_exactly_at_limit(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'order_status' => 'delivering',
            'fulfillment_held_at' => now()->subMinutes(30), // exactly at default limit
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }

    // Test 2: held with fulfillment_held_at just over limit → overdue
    public function test_held_just_over_limit(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'order_status' => 'delivering',
            'fulfillment_held_at' => now()->subMinutes(31),
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }

    // Test 3: held with fulfillment_held_at null → overdue ("start time unknown")
    public function test_held_null_held_at(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'order_status' => 'delivering',
            'fulfillment_held_at' => null,
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }

    // Test 4: held with order_status null → overdue (order_status null is kept by SQL filter)
    public function test_held_null_order_status(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'order_status' => null,
            'fulfillment_held_at' => null,
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }

    // Test 5: warning with api_created_at exactly at limit → overdue
    public function test_warning_exactly_at_limit(): void
    {
        Carbon::setTestNow(Carbon::now());
        $order = $this->createOrder([
            'fulfillment_status' => null,
            'order_status' => 'delivering',
            'api_created_at' => now()->subMinutes(30),
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }

    // Test 5: warning with api_created_at null → overdue ("start time unknown")
    public function test_warning_null_api_created_at(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => null,
            'order_status' => 'delivering',
            'api_created_at' => null,
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }

    // Test 6: awaiting_payment never counted as overdue
    public function test_awaiting_payment_never_overdue(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => null,
            'order_status' => 'unpaid',
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(0, $result['overdue']);
    }

    // Test 7: cancelled/refunded never counted as overdue (even if held/unknown)
    public function test_cancelled_refunded_never_overdue(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'order_status' => 'cancelled',
            'fulfillment_held_at' => now()->subMinutes(31),
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(0, $result['overdue']);
    }

    // Test 8: purchased never counted as overdue
    public function test_purchased_never_overdue(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'purchased',
            'fulfillment_held_at' => now()->subMinutes(31),
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(0, $result['overdue']);
    }

    // Test 9: imported (completed with null payment_confirmed_at) never counted as overdue
    public function test_imported_never_overdue(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => null,
            'order_status' => 'completed',
            'payment_confirmed_at' => null,
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(0, $result['overdue']);
    }

    // Test 10: unknown with payment_confirmed_at (reconciling) counted as overdue
    public function test_unknown_with_payment_confirmed_overdue(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'unknown',
            'payment_confirmed_at' => now()->subMinutes(31),
            'fulfillment_held_at' => now()->subMinutes(31),
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }

    // Test 11: held with awaiting_confirmation → overdue (per plan: every held order counts as overdue)
    public function test_held_awaiting_confirmation_is_overdue(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'order_status' => 'awaiting_confirmation',
            'fulfillment_held_at' => null,
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
        $this->assertSame(0, $result['needs_checking']);
    }

    // Test 12: stuck claim with fulfillment_claimed_at over threshold → stuck_claims
    public function test_stuck_claim_over_threshold(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'claimed',
            'fulfillment_claimed_at' => now()->subMinutes(31),
            'fulfillment_held_at' => null,
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['stuck_claims']);
    }

    // Test 13: stuck claim with fulfillment_claimed_at null → stuck_claims with "(start time unknown)"
    public function test_stuck_claim_null_claimed_at(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'claimed',
            'fulfillment_claimed_at' => null,
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['stuck_claims']);
    }

    // Test 14: stuck claim label text never says "retry" alone
    public function test_stuck_claim_label_no_retry_alone(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'claimed',
            'fulfillment_claimed_at' => now()->subMinutes(31),
        ]);

        $label = $this->service->getStuckClaimLabel($order);
        $this->assertStringNotContainsString('retry', strtolower(str_replace('check supplier before retrying', '', $label)));
        $this->assertStringContainsString('check supplier before retrying', $label);
    }

    // Test 15: G2A and G2G both counted (same table, same columns)
    public function test_g2a_and_g2g_both_counted(): void
    {
        $this->createOrder([
            'marketplace' => MarketplaceOrder::MARKETPLACE_G2G,
            'fulfillment_status' => 'held',
            'fulfillment_held_at' => now()->subMinutes(31),
        ]);

        $this->createOrder([
            'marketplace' => MarketplaceOrder::MARKETPLACE_G2A,
            'fulfillment_status' => 'held',
            'fulfillment_held_at' => now()->subMinutes(31),
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(2, $result['overdue']);
    }

    // Test 16: null start time does not crash
    public function test_null_start_time_no_crash(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_held_at' => null,
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        // Should not crash, just count as overdue
        $this->assertSame(1, $result['overdue']);
    }

    // Test 17: null-status delivering with payment_confirmed_at set → overdue (warning type)
    public function test_null_status_delivering_payment_confirmed(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => null,
            'order_status' => 'delivering',
            'payment_confirmed_at' => now()->subMinutes(31),
            'api_created_at' => now()->subMinutes(31),
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }

    // Test 18: claimed order with old fulfillment_held_at (and claimed) → stuck_claims
    public function test_claimed_with_old_held_at(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'claimed',
            'fulfillment_claimed_at' => now()->subMinutes(31),
            'fulfillment_held_at' => now()->subMinutes(60), // old held_at but now claimed
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['stuck_claims']);
    }

    // Test 19: unknown + payment_confirmed_at null + unrecognised order_status = overdue
    public function test_unknown_null_payment_unrecognised_status_overdue(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'unknown',
            'order_status' => 'weird_status',
            'payment_confirmed_at' => null,
            'fulfillment_held_at' => now()->subMinutes(31),
        ]);

        $result = $this->service->countOverdueAndNeedsChecking();
        $this->assertSame(1, $result['overdue']);
    }
}