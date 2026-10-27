<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Models\User;
use App\Services\Fulfilment\FulfilmentRecovery;
use App\Services\Suppliers\Data\SupplierOrderResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * Getting a stuck order moving again.
 *
 * Every safeguard in the purchase path ends by holding the order or marking it
 * unknown. Until this existed, those orders had no exit: the safeguards built a
 * queue nobody could act on.
 *
 * The rule the whole thing turns on is the one the purchase path already draws.
 * A held order was never bought, so retrying it is ordinary. An unknown order is one
 * a supplier went quiet on, and it may already have been charged — so it is never
 * retried, only resolved by a person who has looked at the supplier's account.
 */
class FulfilmentRecoveryTest extends TestCase
{
    use FakesSuppliers;
    use RefreshDatabase;

    private const PRODUCT = 'g2g-product-abc';

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = Product::create([
            'slug'           => 'amazon-50-eur',
            'name'           => 'Amazon 50 EUR',
            'price_incl_vat' => 45.00,
            'price_currency' => 'eur',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $this->product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'amazon-50-eur',
            'cost_price'      => 45.00,
            'cost_price_usd'  => 45.00,
            'currency'        => 'EUR',
            'stock_available' => true,
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'     => $this->product->id,
            'g2g_product_id' => self::PRODUCT,
            'supplier_cost'  => 45.00,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    private function order(array $overrides = []): MarketplaceOrder
    {
        // The fulfilment columns (and payment_confirmed_at) are not
        // mass-assignable, on purpose, so the fixture sets them the same way
        // the application does.
        $fulfilment = array_filter(
            $overrides,
            fn ($key) => str_starts_with($key, 'fulfillment_') || $key === 'payment_confirmed_at',
            ARRAY_FILTER_USE_KEY
        );

        $order = MarketplaceOrder::create(array_merge([
            'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'           => 'ORDER-1',
            'order_status'       => 'paid',
            'amount'             => 60.00,
            'unit_price'         => 60.00,
            'purchased_qty'      => 1,
            'currency'           => 'EUR',
            'checkout_currency'  => 'EUR',
            'product_id'         => self::PRODUCT,
        ], array_diff_key($overrides, $fulfilment)));

        $order->forceFill($fulfilment + [
            // This file's own concern is the recovery mechanics (retry,
            // reconcile), not the payment-timing gate -- every order here
            // represents one that genuinely was paid, same as canRetry()
            // itself now requires before anything else.
            'payment_confirmed_at' => now(),
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'Something needed fixing.',
        ])->save();

        return $order;
    }

    private function recovery(): FulfilmentRecovery
    {
        return app(FulfilmentRecovery::class);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    // --------------------------------------------------------------- retry

    /** The exit from a held order: fix the cause, retry, and it buys normally. */
    public function test_a_held_order_can_be_retried(): void
    {
        $order    = $this->order();
        $supplier = $this->fakeSupplier('relograde');

        $outcome = $this->recovery()->retry($order, 'ops@digvault.test');

        $this->assertTrue($outcome->purchasedSuccessfully());
        $this->assertSame(1, $supplier->orderCalls);
        $this->assertSame('purchased', $order->fresh()->fulfillment_status);
        $this->assertSame('relograde', $order->fresh()->fulfillment_supplier);
    }

    /** A retry runs the same safeguards, so a cause that is still broken still holds. */
    public function test_a_retry_still_applies_every_safeguard(): void
    {
        $order    = $this->order(['product_id' => 'not-a-mapped-product']);
        $supplier = $this->fakeSupplier('relograde');

        $outcome = $this->recovery()->retry($order);

        $this->assertFalse($outcome->purchasedSuccessfully());
        $this->assertSame(0, $supplier->orderCalls);
        $this->assertSame('held', $order->fresh()->fulfillment_status);
    }

    /**
     * The one that protects the money.
     *
     * An unknown order may already have been charged, so a retry is refused outright
     * rather than being allowed to pay twice.
     */
    public function test_an_unknown_order_cannot_be_retried(): void
    {
        $order = $this->order([
            'fulfillment_status'     => 'unknown',
            'fulfillment_claimed_at' => now(),
            'fulfillment_supplier'   => 'relograde',
        ]);

        $supplier = $this->fakeSupplier('relograde');

        $outcome = $this->recovery()->retry($order);

        $this->assertFalse($outcome->purchasedSuccessfully());
        $this->assertSame(0, $supplier->orderCalls);
        $this->assertStringContainsString('awaiting reconciliation', $outcome->message);
    }

    /** Nor can one that is already bought. */
    public function test_a_purchased_order_cannot_be_retried(): void
    {
        $order = $this->order([
            'fulfillment_status'     => 'purchased',
            'fulfillment_claimed_at' => now(),
        ]);

        $supplier = $this->fakeSupplier('relograde');

        $this->recovery()->retry($order);

        $this->assertSame(0, $supplier->orderCalls);
    }

    // ---------------------------------------------------------- reconciling

    /** The supplier did charge: record what it delivered and close the order. */
    public function test_an_order_can_be_settled_as_charged(): void
    {
        $order = $this->order([
            'fulfillment_status'     => 'unknown',
            'fulfillment_claimed_at' => now(),
            'fulfillment_supplier'   => 'relograde',
        ]);

        $this->recovery()->markSettled($order, 'relograde', 'RELO-88', ['KEY-1', 'KEY-2'], 'ops@digvault.test');

        $order->refresh();

        $this->assertSame('purchased', $order->fulfillment_status);
        $this->assertSame('RELO-88', $order->fulfillment_reference);
        $this->assertNull($order->fulfillment_error);

        $delivered = OrderDelivery::forOrder('g2g', 'ORDER-1')->pluck('delivery_value');

        $this->assertCount(2, $delivered);
        $this->assertContains('KEY-1', $delivered);
    }

    /** Blank lines in a pasted list of codes are not deliveries. */
    public function test_empty_codes_are_ignored(): void
    {
        $order = $this->order(['fulfillment_status' => 'unknown', 'fulfillment_claimed_at' => now()]);

        $this->recovery()->markSettled($order, 'relograde', 'RELO-89', ['KEY-1', '', '  ']);

        $this->assertSame(1, OrderDelivery::forOrder('g2g', 'ORDER-1')->count());
    }

    /**
     * The supplier did not charge: release the claim so it can be bought again.
     *
     * This is the action that could turn a possible double payment into a real one,
     * which is why it is a separate explicit decision rather than part of a retry.
     */
    public function test_releasing_a_claim_makes_an_order_retryable_again(): void
    {
        $order = $this->order([
            'fulfillment_status'     => 'unknown',
            'fulfillment_claimed_at' => now(),
            'fulfillment_supplier'   => 'relograde',
        ]);

        $this->assertFalse($this->recovery()->canRetry($order));

        $this->recovery()->releaseClaim($order, 'No matching charge found.', 'ops@digvault.test');

        $order->refresh();

        $this->assertSame('held', $order->fulfillment_status);
        $this->assertNull($order->fulfillment_claimed_at);
        $this->assertTrue($this->recovery()->canRetry($order));
    }

    /** And then it really can be bought. */
    public function test_a_released_order_buys_on_the_next_retry(): void
    {
        $order = $this->order([
            'fulfillment_status'     => 'unknown',
            'fulfillment_claimed_at' => now(),
        ]);

        $supplier = $this->fakeSupplier('relograde');

        $this->recovery()->releaseClaim($order, 'No charge found.');
        $outcome = $this->recovery()->retry($order->fresh());

        $this->assertTrue($outcome->purchasedSuccessfully());
        $this->assertSame(1, $supplier->orderCalls);
    }

    /** Every recovery action is written down, because it is money being decided. */
    public function test_recovery_actions_are_logged(): void
    {
        $order = $this->order(['fulfillment_status' => 'unknown', 'fulfillment_claimed_at' => now()]);

        $this->recovery()->markSettled($order, 'relograde', 'RELO-90', [], 'ops@digvault.test');

        $log = DB::table('sync_logs')->where('type', 'order_purchase')->latest('id')->first();

        $this->assertStringContainsString('ops@digvault.test', $log->message);
        $this->assertStringContainsString('RELO-90', $log->message);
    }

    // -------------------------------------------------------------- screen

    public function test_an_admin_can_retry_from_the_orders_screen(): void
    {
        $order    = $this->order();
        $supplier = $this->fakeSupplier('relograde');

        $this->actingAs($this->admin())
            ->post(route('admin.g2g.orders.retry', $order->id))
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertSame(1, $supplier->orderCalls);
    }

    /**
     * The exact risk this engagement's client reported: a supplier purchase
     * happening before payment was actually confirmed -- fixed for the
     * automatic webhook path already (G2GWebhookController only buys on
     * order.confirmed now), and reachable here too, through the manual
     * "Retry" button, until canRetry() checked for it as well.
     */
    public function test_an_order_never_confirmed_as_paid_cannot_be_retried(): void
    {
        $order = $this->order(['payment_confirmed_at' => null]);
        $supplier = $this->fakeSupplier('relograde');

        $this->assertFalse($this->recovery()->canRetry($order));

        $this->actingAs($this->admin())
            ->post(route('admin.g2g.orders.retry', $order->id))
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'This order has not been confirmed as paid yet, so it cannot be bought from a supplier.']);

        $this->assertSame(0, $supplier->orderCalls);
    }

    public function test_a_failed_retry_reports_why(): void
    {
        $order = $this->order(['product_id' => 'not-a-mapped-product']);
        $this->fakeSupplier('relograde');

        $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.orders.retry', $order->id))
            ->assertStatus(422)
            ->assertJson(['status' => 'error']);
    }

    public function test_an_admin_can_reconcile_a_charged_order(): void
    {
        $order = $this->order([
            'fulfillment_status'     => 'unknown',
            'fulfillment_claimed_at' => now(),
            'fulfillment_supplier'   => 'relograde',
        ]);

        $this->actingAs($this->admin())
            ->post(route('admin.g2g.orders.reconcile', $order->id), [
                'outcome'            => 'charged',
                'supplier_key'       => 'relograde',
                'supplier_reference' => 'RELO-91',
                'codes'              => "KEY-A\nKEY-B",
            ])
            ->assertOk();

        $this->assertSame('purchased', $order->fresh()->fulfillment_status);
        $this->assertSame(2, OrderDelivery::forOrder('g2g', 'ORDER-1')->count());
    }

    /** Recording a charge without its reference would leave nothing to reconcile against. */
    public function test_a_charged_reconciliation_needs_a_reference(): void
    {
        $order = $this->order(['fulfillment_status' => 'unknown', 'fulfillment_claimed_at' => now()]);

        $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.orders.reconcile', $order->id), ['outcome' => 'charged'])
            ->assertStatus(422);
    }

    public function test_an_admin_can_release_an_uncharged_order(): void
    {
        $order = $this->order([
            'fulfillment_status'     => 'unknown',
            'fulfillment_claimed_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->post(route('admin.g2g.orders.reconcile', $order->id), [
                'outcome' => 'not_charged',
                'reason'  => 'Nothing found on the supplier account.',
            ])
            ->assertOk();

        $this->assertNull($order->fresh()->fulfillment_claimed_at);
    }

    /** The screen has to surface the orders that are waiting on someone. */
    public function test_orders_needing_attention_can_be_filtered(): void
    {
        $this->order(['order_id' => 'HELD-1', 'fulfillment_status' => 'held']);
        $this->order(['order_id' => 'UNKNOWN-1', 'fulfillment_status' => 'unknown']);
        $this->order(['order_id' => 'DONE-1', 'fulfillment_status' => 'purchased']);

        $data = $this->actingAs($this->admin())
            ->get(route('admin.g2g.orders.data').'?draw=1&start=0&length=10&fulfillment=attention')
            ->assertOk()
            ->json();

        $this->assertSame(2, $data['recordsFiltered']);
    }
}
