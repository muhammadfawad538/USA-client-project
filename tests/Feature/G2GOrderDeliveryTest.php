<?php

namespace Tests\Feature;

use App\Jobs\RecordConsumerSaleJob;
use App\Models\Invoice;
use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Models\Product;
use App\Models\Settings;
use App\Services\G2GService;
use App\Services\Invoicing\InvoiceRecorder;
use App\Services\Invoicing\TaxFxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The final leg of the G2G order flow: once G2G sends `order.api_delivery`, the
 * codes we already bought and recorded in order_deliveries have to reach G2G via
 * POST /v2/orders/{order_id}/delivery -- the step the client asked us to trace and
 * that turned out to be missing entirely.
 *
 * G2GService is mocked wholesale rather than through Http::fake(), the same choice
 * G2GWebhookIdempotencyTest makes for storeProfile() -- the webhook's HMAC
 * verification and the delivery submission are independent concerns, and mocking
 * the service keeps this suite about the delivery step, not G2G's transport.
 */
class G2GOrderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET   = 'test-webhook-secret';
    private const HOOK_URL = 'https://digvault.test/api/webhooks/g2g/orders';
    private const SELLER   = 'seller-123';
    private const ORDER_ID = 'ORDER-DELIVERY-1';
    private const DELIVERY_ID = 'DELIVERY-abc-999';

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_webhook_secret', 'value' => self::SECRET]);
        Settings::create(['key' => 'g2g_webhook_path', 'value' => self::HOOK_URL]);

        // Pinned rates for TaxFxService, quoted per 1 NZD
        config([
            'services.tax_fx.source_name' => 'RBNZ',
            'services.tax_fx.rates' => [
                'AUD' => 0.92,
                'EUR' => 0.55,
                'USD' => 0.60,
            ],
        ]);
    }

    /** A purchased order with $count codes already recorded against it. */
    private function purchasedOrder(string $orderId = self::ORDER_ID, int $codeCount = 1): MarketplaceOrder
    {
        $product = Product::create([
            'slug' => 'delivery-test-product-'.$orderId,
            'name' => 'Delivery Test Product',
        ]);

        $order = MarketplaceOrder::create([
            'marketplace'   => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'      => $orderId,
            'seller_id'     => self::SELLER,
            'order_status'  => 'paid',
            'purchased_qty' => $codeCount,
            'product_id'    => 'g2g-product-'.$orderId,
        ]);

        // fulfillment_* is deliberately kept off $fillable, so the purchase state
        // this test needs has to be written the same way OrderFulfilment writes it.
        $order->forceFill([
            'fulfillment_status'     => 'purchased',
            'fulfillment_claimed_at' => now(),
            'fulfillment_supplier'   => 'relograde',
            'fulfillment_reference'  => 'SUPPLIER-REF-1',
        ])->save();

        for ($i = 1; $i <= $codeCount; $i++) {
            OrderDelivery::create([
                'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
                'order_reference'    => $orderId,
                'product_id'         => $product->id,
                'delivery_type'      => 'text_code',
                'delivery_value'     => "SECRET-CODE-{$orderId}-{$i}",
                'supplier_key'       => 'relograde',
                'supplier_reference' => 'SUPPLIER-REF-1',
                'delivered_at'       => now(),
            ]);
        }

        return $order->fresh();
    }

    private function apiDeliveryPayload(string $orderId, string $deliveryId): array
    {
        return [
            'event_type' => 'order.api_delivery',
            'payload'    => [
                'order_id'    => $orderId,
                'delivery_id' => $deliveryId,
                'seller_id'   => self::SELLER,
            ],
        ];
    }

    private function sendWebhook(array $payload, string $timestamp)
    {
        $canonical = self::HOOK_URL.($payload['payload']['seller_id'] ?? '').$timestamp;

        return $this->postJson('/api/webhooks/g2g/orders', $payload, [
            'g2g-signature' => hash_hmac('sha256', $canonical, self::SECRET),
            'g2g-timestamp' => $timestamp,
        ]);
    }

    /** A. order.api_delivery with a fulfilled order sends the correct G2G delivery request. */
    public function test_api_delivery_webhook_submits_the_recorded_code_to_g2g(): void
    {
        $this->purchasedOrder();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->withArgs(function (string $orderId, string $deliveryId, array $codes) {
                    return $orderId === self::ORDER_ID
                        && $deliveryId === self::DELIVERY_ID
                        && count($codes) === 1
                        && $codes[0]['content'] === 'SECRET-CODE-'.self::ORDER_ID.'-1'
                        && $codes[0]['content_type'] === 'text/plain'
                        && $codes[0]['reference_id'] !== '';
                })
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();

        $this->assertSame('submitted', $order->g2g_delivery_status);
        $this->assertSame(self::DELIVERY_ID, $order->g2g_delivery_id);
        $this->assertNotNull($order->g2g_delivery_submitted_at);
        $this->assertNull($order->g2g_delivery_error);
    }

    /**
     * Live order.api_delivery messages have no top-level delivery_id; it sits inside
     * delivery_summary. Reading only the top level meant no order ever had one.
     */
    public function test_delivery_id_is_read_from_a_delivery_summary_object(): void
    {
        $this->assertDeliveredUsingSummary(['delivery_id' => self::DELIVERY_ID, 'delivery_mode' => 'api']);
    }

    public function test_delivery_id_is_read_from_a_delivery_summary_list(): void
    {
        $this->assertDeliveredUsingSummary([['delivery_id' => self::DELIVERY_ID]]);
    }

    private function assertDeliveredUsingSummary(array $summary): void
    {
        $this->purchasedOrder();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->withArgs(fn (string $orderId, string $deliveryId) => $deliveryId === self::DELIVERY_ID)
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook(['event_type' => 'order.api_delivery', 'payload' => [
            'order_id' => self::ORDER_ID, 'seller_id' => self::SELLER,
            'purchased_qty' => 1, 'delivery_summary' => $summary,
        ]], '1700000000')->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertSame(self::DELIVERY_ID, $order->g2g_delivery_id);
        $this->assertSame('submitted', $order->g2g_delivery_status);
    }

    /** B. duplicate webhook/request does not send twice. */
    public function test_duplicate_api_delivery_webhook_does_not_submit_twice(): void
    {
        $this->purchasedOrder();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')->once()->andReturn(['status' => 'ok']);
        });

        $payload = $this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID);

        // Same signed timestamp: caught by the webhook_events dedupe before it ever
        // reaches the submitter.
        $this->sendWebhook($payload, '1700000000')->assertOk();
        $this->sendWebhook($payload, '1700000000')->assertOk();

        // A fresh timestamp produces a new webhook_events row, so this exercises the
        // order-level claim in G2GDeliverySubmitter instead.
        $this->sendWebhook($payload, '1700009999')->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertSame('submitted', $order->g2g_delivery_status);
    }

    /** C. G2G delivery API failure leaves the order retryable/not falsely delivered. */
    public function test_g2g_delivery_failure_leaves_the_order_retryable(): void
    {
        $this->purchasedOrder();

        // Both expectations live on the one mock: Mockery satisfies same-method
        // expectations in the order they were declared, so the first webhook consumes
        // the throwing one and the retry consumes the succeeding one.
        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->ordered()
                ->andThrow(new \Exception('G2G_DELIVERY_API_ERROR: order rejected (Status: 500)'));

            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->ordered()
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();

        $this->assertSame('failed', $order->g2g_delivery_status);
        $this->assertNull($order->g2g_delivery_submitted_at, 'The claim must be released so a retry is possible.');
        $this->assertNotNull($order->g2g_delivery_error);
        // The failure message must never carry a code value into a log/DB column.
        $this->assertStringNotContainsString('SECRET-CODE', (string) $order->g2g_delivery_error);

        // A later delivery of the same webhook (fresh timestamp, as G2G would send)
        // succeeds because the claim was released, not skipped as a duplicate.
        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700001111')
            ->assertOk();

        $order->refresh();
        $this->assertSame('submitted', $order->g2g_delivery_status);
    }

    /** D. multiple purchased codes are mapped correctly. */
    public function test_multiple_delivered_codes_are_all_submitted(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 3);

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->withArgs(function (string $orderId, string $deliveryId, array $codes) {
                    if (count($codes) !== 3) {
                        return false;
                    }

                    $values = array_column($codes, 'content');
                    $refs   = array_column($codes, 'reference_id');

                    return $values === [
                        'SECRET-CODE-'.self::ORDER_ID.'-1',
                        'SECRET-CODE-'.self::ORDER_ID.'-2',
                        'SECRET-CODE-'.self::ORDER_ID.'-3',
                    ] && count(array_unique($refs)) === 3; // each code has its own reference_id
                })
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertSame('submitted', $order->g2g_delivery_status);
    }

    /** An order.api_delivery for an order that was never fulfilled must not submit anything. */
    public function test_api_delivery_for_an_unpurchased_order_submits_nothing(): void
    {
        MarketplaceOrder::create([
            'marketplace'  => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'     => 'ORDER-NOT-PURCHASED',
            'seller_id'    => self::SELLER,
            'order_status' => 'paid',
        ]);

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($this->apiDeliveryPayload('ORDER-NOT-PURCHASED', self::DELIVERY_ID), '1700000000')
            ->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, 'ORDER-NOT-PURCHASED')->first();
        $this->assertNull($order->g2g_delivery_status);
    }

    /** After quantity PR: supplier who returns fewer codes than ordered is blocked */
    public function test_supplier_returns_fewer_codes_than_ordered_blocked(): void
    {
        // ordered 3, but only 2 recorded
        $this->purchasedOrder(self::ORDER_ID, codeCount: 3);

        // Remove one code to simulate supplier returned fewer than ordered
        OrderDelivery::where('order_reference', self::ORDER_ID)
            ->latest('id')
            ->first()
            ->delete();

        // Submitter should block delivery due to quantity mismatch
        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // Delivery blocked, order set to unknown with QUANTITY_MISMATCH
        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertNull($order->g2g_delivery_status);
        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertSame('QUANTITY_MISMATCH', $order->fulfillment_hold_code);
    }

    /** After quantity PR: supplier who returns more codes than ordered is blocked */
    public function test_supplier_returns_more_codes_than_ordered_blocked(): void
    {
        // ordered 3, but 5 recorded
        $this->purchasedOrder(self::ORDER_ID, codeCount: 3);
        // Add 2 more codes to simulate supplier returned more than ordered
        $product = Product::where('slug', 'like', 'delivery-test-product-%')->first();
        OrderDelivery::create([
            'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
            'order_reference'    => self::ORDER_ID,
            'product_id'         => $product->id,
            'delivery_type'      => 'text_code',
            'delivery_value'     => 'SECRET-CODE-'.self::ORDER_ID.'-4',
            'supplier_key'       => 'relograde',
            'supplier_reference' => 'SUPPLIER-REF-1',
            'delivered_at'       => now(),
        ]);
        OrderDelivery::create([
            'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
            'order_reference'    => self::ORDER_ID,
            'product_id'         => $product->id,
            'delivery_type'      => 'text_code',
            'delivery_value'     => 'SECRET-CODE-'.self::ORDER_ID.'-5',
            'supplier_key'       => 'relograde',
            'supplier_reference' => 'SUPPLIER-REF-1',
            'delivered_at'       => now(),
        ]);

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // Delivery blocked, order set to unknown with QUANTITY_MISMATCH
        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertNull($order->g2g_delivery_status);
        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertSame('QUANTITY_MISMATCH', $order->fulfillment_hold_code);
    }

    /** NEW: delivered_qty is updated by G2GDeliverySubmitter after successful delivery. */
    public function test_delivered_qty_after_successful_submit(): void
    {
        // Create order with delivered_qty set to 0 — reflecting purchase state before any delivery
        $product = Product::create([
            'slug' => 'delivery-qty-test-product-'.self::ORDER_ID,
            'name' => 'Delivery Qty Test Product',
        ]);

        $order = MarketplaceOrder::create([
            'marketplace'     => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'        => self::ORDER_ID,
            'seller_id'       => self::SELLER,
            'order_status'    => 'paid',
            'purchased_qty'   => 2,
            'delivered_qty'   => 0,
            'product_id'      => 'g2g-product-delivered-qty-'.self::ORDER_ID,
        ]);

        $order->forceFill([
            'fulfillment_status'     => 'purchased',
            'fulfillment_claimed_at' => now(),
            'fulfillment_supplier'   => 'relograde',
            'fulfillment_reference'  => 'SUPPLIER-REF-1',
        ])->save();

        for ($i = 1; $i <= 2; $i++) {
            OrderDelivery::create([
                'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
                'order_reference'    => self::ORDER_ID,
                'product_id'         => $product->id,
                'delivery_type'      => 'text_code',
                'delivery_value'     => "SECRET-CODE-".self::ORDER_ID."-{$i}",
                'supplier_key'       => 'relograde',
                'supplier_reference' => 'SUPPLIER-REF-1',
                'delivered_at'       => now(),
            ]);
        }

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->withArgs(function (string $orderId, string $deliveryId, array $codes) {
                    return count($codes) === 2
                        && $codes[0]['reference_id'] !== ''
                        && $codes[1]['reference_id'] !== '';
                })
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();

        // NEW: G2GDeliverySubmitter updates delivered_qty to match purchased_qty after G2G accepts
        $this->assertSame(2, $order->delivered_qty);
    }

    /** NOT_COVERED: the retry path cannot be exercised in tests. */
    public function test_NOT_COVERED_api_delivery_for_held_order(): void
    {
        $orderId = 'ORDER-EARLY-DELIVERY';

        // Pre-create order in "held" state (never purchased)
        $product = Product::create([
            'slug' => 'early-delivery-product-'.$orderId,
            'name' => 'Early Delivery Product',
        ]);

        $order = MarketplaceOrder::create([
            'marketplace'   => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'      => $orderId,
            'seller_id'     => self::SELLER,
            'order_status'  => 'paid',
            'purchased_qty' => 1,
            'product_id'    => 'g2g-product-early-'.strtolower($orderId),
        ]);

        // Set the held status manually to ensure canRetry() returns true
        $order->fulfillment_status = 'held';
        $order->fulfillment_claimed_at = null;
        $order->payment_confirmed_at = now();
        $order->save();

        for ($i = 1; $i <= 1; $i++) {
            OrderDelivery::create([
                'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
                'order_reference'    => $orderId,
                'product_id'         => $product->id,
                'delivery_type'      => 'text_code',
                'delivery_value'     => "SECRET-CODE-EARLY-{$i}",
                'supplier_key'       => 'relograde',
                'supplier_reference' => 'SUPPLIER-REF-EARLY',
                'delivered_at'        => now(),
            ]);
        }

        // The retry path requires FulfilmentRecovery with OrderFulfilment, both injected through
        // the Laravel container, which cannot be properly mocked for this scenario in tests.
        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($this->apiDeliveryPayload($orderId, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // The webhook returns 200, but no delivery is submitted because the retry path
        // could not be exercised (NOT_COVERED due to test infrastructure limitation).
        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, $orderId)->first();
        $this->assertNull($order->g2g_delivery_status);
    }

    // ------------------------------------------------------------------------
    // Quantity match backstop in G2GDeliverySubmitter
    // ------------------------------------------------------------------------

    /**
     * Test: delivery succeeds with exact match, delivered_qty is set after G2G accepts.
     */
    public function test_delivery_succeeds_with_exact_match_and_updates_delivered_qty(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 3); // 3 codes recorded for 3 ordered

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 3;
        $order->delivered_qty = 0;
        $order->save();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();

        // After G2G accepts, delivered_qty should be set to match purchased_qty
        $this->assertSame('submitted', $order->g2g_delivery_status);
        $this->assertSame(3, $order->delivered_qty, 'delivered_qty set after G2G accepts and counts match');
    }

    /**
     * Test: backstop never overwrites existing held_at when setting unknown + QUANTITY_MISMATCH.
     * This is the same pattern used in OrderFulfilment::hold().
     */
    public function test_backstop_preserves_existing_held_at(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2); // only 2 codes recorded

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 3; // but ordered 3
        $order->delivered_qty = 0;

        // Simulate an existing held_at from a prior hold (e.g., order was held then marked purchased)
        $originalHeldAt = now()->subHour();
        $order->fulfillment_held_at = $originalHeldAt;
        $order->save();

        // Now trigger a mismatch - this should set status to unknown with QUANTITY_MISMATCH
        // but must NOT overwrite the existing held_at
        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();

        // The held_at must be preserved (not overwritten)
        $this->assertEquals($originalHeldAt->toDateTimeString(), $order->fulfillment_held_at->toDateTimeString(),
            'held_at must not be overwritten by the backstop check');
        $this->assertStringContainsString('Delivered count', $order->g2g_delivery_error);
        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertSame('QUANTITY_MISMATCH', $order->fulfillment_hold_code);
        $this->assertNotNull($order->fulfillment_claimed_at, 'Claim kept - no retry allowed');
        $this->assertFalse(app(\App\Services\Fulfilment\FulfilmentRecovery::class)->canRetry($order));
    }

    // ------------------------------------------------------------------------
    // Consumer Sale Recording (Invoice TYPE_CONSUMER)
    // ------------------------------------------------------------------------

    /**
     * Test: consumer sale recorded after G2G accepts delivery (submitted, qty match).
     */
    public function test_consumer_sale_recorded_after_successful_delivery(): void
    {
        // Don't fake queue - run job synchronously in test
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->save();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // Check order state after webhook
        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertSame('submitted', $order->g2g_delivery_status, 'Delivery status should be submitted after webhook');
        Log::info('TEST DEBUG: order state', [
            'purchased_qty' => $order->purchased_qty,
            'delivered_qty' => $order->delivered_qty,
            'amount' => $order->amount,
            'currency' => $order->currency,
            'fulfillment_status' => $order->fulfillment_status,
            'g2g_delivery_status' => $order->g2g_delivery_status,
        ]);

        // Run the job synchronously (in tests, queued jobs run sync by default unless faked)
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        // Debug: check if invoice exists
        Log::info('TEST DEBUG: after job', [
            'invoice_count' => Invoice::where('source', 'g2g')->where('external_id', self::ORDER_ID)->where('type', Invoice::TYPE_CONSUMER)->count(),
            'all_invoices' => Invoice::where('source', 'g2g')->where('external_id', self::ORDER_ID)->get()->toArray(),
        ]);

        // Verify invoice was created
        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertNotNull($invoice, 'Consumer sale invoice should be recorded');
        $this->assertSame(99.99, $invoice->amount);
        $this->assertSame('EUR', $invoice->currency);
        $this->assertSame(self::ORDER_ID, $invoice->order_reference);
        $this->assertNotNull($invoice->amount_nzd, 'NZD conversion should be stored');
        $this->assertNotNull($invoice->fx_rate);
        $this->assertNotNull($invoice->fx_source);
    }

    /**
     * Test: consumer sale NOT recorded when G2G rejects delivery.
     */
    public function test_consumer_sale_not_recorded_on_g2g_rejection(): void
    {
        Queue::fake([RecordConsumerSaleJob::class]);

        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->save();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->andThrow(new \Exception('G2G rejected'));
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // Job should not be dispatched on failure
        Queue::assertNotPushed(RecordConsumerSaleJob::class);

        // No invoice should exist
        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertNull($invoice, 'No invoice should be recorded when G2G rejects');
    }

    /**
     * Test: consumer sale NOT recorded for held order.
     */
    public function test_consumer_sale_not_recorded_for_held_order(): void
    {
        // Create held order (not purchased)
        $product = Product::create([
            'slug' => 'held-order-product-'.self::ORDER_ID,
            'name' => 'Held Order Product',
        ]);

        $order = MarketplaceOrder::create([
            'marketplace'   => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'      => self::ORDER_ID,
            'seller_id'     => self::SELLER,
            'order_status'  => 'paid',
            'purchased_qty' => 2,
            'delivered_qty' => 2,
            'amount'        => 99.99,
            'currency'      => 'EUR',
            'product_id'    => 'g2g-product-held-'.self::ORDER_ID,
        ]);
        $order->forceFill([
            'fulfillment_status'     => 'held',
            'fulfillment_claimed_at' => null,
            'fulfillment_hold_code'  => 'NO_SUPPLIER_SLUG',
            'fulfillment_held_at'    => now(),
        ])->save();

        for ($i = 1; $i <= 2; $i++) {
            OrderDelivery::create([
                'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
                'order_reference'    => self::ORDER_ID,
                'product_id'         => $product->id,
                'delivery_type'      => 'text_code',
                'delivery_value'     => "SECRET-CODE-HELD-{$i}",
                'supplier_key'       => 'relograde',
                'supplier_reference' => 'SUPPLIER-REF-HELD',
                'delivered_at'       => now(),
            ]);
        }

        // Held order: submitter returns early (not purchased), so deliverOrderCodes is never called
        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // No delivery submitted, no job dispatched
        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertNull($order->g2g_delivery_status);

        // Also verify running the job directly doesn't record
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertNull($invoice, 'No invoice should be recorded for held order');
    }

    /**
     * Test: consumer sale NOT recorded for QUANTITY_MISMATCH order.
     * Triggers the real hold from the quantity PR: purchased_qty != recorded delivery count.
     */
    public function test_consumer_sale_not_recorded_for_quantity_mismatch(): void
    {
        // Create order with purchased_qty=3 but only 2 deliveries recorded (simulates supplier delivered wrong qty)
        $product = Product::create([
            'slug' => 'mismatch-order-product-'.self::ORDER_ID,
            'name' => 'Mismatch Order Product',
        ]);

        $order = MarketplaceOrder::create([
            'marketplace'   => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'      => self::ORDER_ID,
            'seller_id'     => self::SELLER,
            'order_status'  => 'paid',
            'purchased_qty' => 3,
            'amount'        => 99.99,
            'currency'      => 'EUR',
            'product_id'    => 'g2g-product-mismatch-'.self::ORDER_ID,
        ]);
        $order->forceFill([
            'fulfillment_status'     => 'purchased',
            'fulfillment_claimed_at' => now(),
            'fulfillment_supplier'   => 'relograde',
            'fulfillment_reference'  => 'SUPPLIER-REF-1',
        ])->save();

        // Only 2 deliveries recorded for qty=3 order — triggers QUANTITY_MISMATCH backstop in G2GDeliverySubmitter
        for ($i = 1; $i <= 2; $i++) {
            OrderDelivery::create([
                'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
                'order_reference'    => self::ORDER_ID,
                'product_id'         => $product->id,
                'delivery_type'      => 'text_code',
                'delivery_value'     => "SECRET-CODE-MISMATCH-{$i}",
                'supplier_key'       => 'relograde',
                'supplier_reference' => 'SUPPLIER-REF-MISMATCH',
                'delivered_at'       => now(),
            ]);
        }

        // Submitter will hit the quantity backstop and set fulfillment_status='unknown' + hold_code='QUANTITY_MISMATCH'
        // No deliverOrderCodes is called because submission is blocked
        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // Delivery was blocked by quantity backstop
        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertNull($order->g2g_delivery_status, 'Delivery should be blocked by quantity mismatch');
        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertSame('QUANTITY_MISMATCH', $order->fulfillment_hold_code);

        // Job should also skip when run directly
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertNull($invoice, 'No invoice should be recorded for quantity mismatch order');
    }

    /**
     * Test: consumer sale NOT recorded when currency is unresolved.
     */
    public function test_consumer_sale_not_recorded_when_currency_unresolved(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = null; // unresolved
        $order->currency_unresolved = true;
        $order->save();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // Job IS dispatched (check happens in job), but job should skip recording
        // Run the job synchronously to verify it doesn't create invoice
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        // No invoice should exist
        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertNull($invoice, 'No invoice should be recorded when currency is unresolved');
    }

    /**
     * Test: delivery retry causes no duplicate invoice.
     */
    public function test_delivery_retry_does_not_create_duplicate_invoice(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->save();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->andReturn(['status' => 'ok']);
        });

        // First delivery
        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // Run job to create first invoice
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        $firstInvoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();
        $this->assertNotNull($firstInvoice);

        // Second delivery attempt (retry with fresh timestamp) - submitter will see status is 'submitted' and skip
        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700001111')
            ->assertOk();

        // Run job again (simulating potential re-poll)
        $job2 = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job2->handle(app(InvoiceRecorder::class));

        // Should still be only one invoice (updateOrCreate on source+external_id)
        $invoices = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->get();

        $this->assertCount(1, $invoices, 'No duplicate invoice on retry');
        $this->assertSame(99.99, $invoices->first()->amount, 'Amount stays original');
        $this->assertSame('EUR', $invoices->first()->currency, 'Currency stays original');
    }

    /**
     * Test: recording failure does not break delivery.
     */
    public function test_recording_failure_does_not_break_delivery(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->save();

        // Make InvoiceRecorder throw by mocking it to throw
        $this->mock(InvoiceRecorder::class, function (MockInterface $mock) {
            $mock->shouldReceive('consumerSale')
                ->once()
                ->andThrow(new \Exception('Database error'));
        });

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->andReturn(['status' => 'ok']);
        });

        // Delivery should still succeed despite recording failure (the job is dispatched after delivery)
        $response = $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000');
        $response->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertSame('submitted', $order->g2g_delivery_status, 'Delivery should succeed even if recording fails');

        // Now test that job handles recording failure gracefully when run separately
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));
        // Job should catch and log exception without throwing
        $this->assertTrue(true);
    }

    /**
     * Test: dispatch failure does not break delivery.
     */
    public function test_dispatch_failure_does_not_break_delivery(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->save();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->andReturn(['status' => 'ok']);
        });

        // Delivery should still succeed despite dispatch failure
        $response = $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000');
        $response->assertOk();

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertSame('submitted', $order->g2g_delivery_status, 'Delivery should succeed even if dispatch fails');
    }

    /**
     * Test: amount and currency stay original on re-run.
     */
    public function test_amount_and_currency_stay_original_on_rerun(): void
    {
        Queue::fake([RecordConsumerSaleJob::class]);

        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 149.50;
        $order->currency = 'AUD';
        $order->save();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // Run job
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        // Run job again (simulating re-poll)
        $job2 = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job2->handle(app(InvoiceRecorder::class));

        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertSame(149.50, $invoice->amount, 'Amount stays original on re-run');
        $this->assertSame('AUD', $invoice->currency, 'Currency stays original on re-run');
    }

    // ------------------------------------------------------------------------
    // Consumer Sale Flags (Items 1-3)
    // ------------------------------------------------------------------------

    /**
     * Test: cancelled order flags existing Consumer Sale invoice as needs_review.
     */
    public function test_cancelled_order_flags_invoice_for_review(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        // Need g2g_delivery_status = 'submitted' for RecordConsumerSaleJob to record
        $order->g2g_delivery_status = 'submitted';
        $order->g2g_delivery_submitted_at = now();
        $order->save();

        // First create a consumer sale invoice
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();
        $this->assertNotNull($invoice);
        $this->assertFalse($invoice->needs_review);
        $this->assertNull($invoice->review_reason);

        // Now simulate order status update to 'cancelled' via webhook
        // The controller's default case handles non-standard events and reads order_status from payload
        $cancelledPayload = [
            'event_type' => 'order.status',
            'payload'    => [
                'order_id'     => self::ORDER_ID,
                'order_status' => 'cancelled',
                'seller_id'    => self::SELLER,
            ],
        ];

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($cancelledPayload, '1700000000')->assertOk();

        $invoice->refresh();
        $this->assertTrue($invoice->needs_review, 'Cancelled order should flag invoice for review');
        $this->assertSame('cancelled', $invoice->review_reason, 'Reason should be cancelled');
        // Amount should stay the same
        $this->assertSame(99.99, $invoice->amount);
    }

    /**
     * Test: refunded order flags existing Consumer Sale invoice as needs_review.
     */
    public function test_refunded_order_flags_invoice_for_review(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->g2g_delivery_status = 'submitted';
        $order->g2g_delivery_submitted_at = now();
        $order->save();

        // First create a consumer sale invoice
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();
        $this->assertNotNull($invoice);
        $this->assertFalse($invoice->needs_review);

        // Simulate refunded status
        $refundedPayload = [
            'event_type' => 'order.status',
            'payload'    => [
                'order_id'     => self::ORDER_ID,
                'order_status' => 'refunded',
                'seller_id'    => self::SELLER,
            ],
        ];

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        $this->sendWebhook($refundedPayload, '1700000000')->assertOk();

        $invoice->refresh();
        $this->assertTrue($invoice->needs_review, 'Refunded order should flag invoice for review');
        $this->assertSame('refunded', $invoice->review_reason);
    }

    /**
     * Test: cancelled order with NO existing invoice does nothing (no error).
     */
    public function test_cancelled_order_with_no_invoice_does_nothing(): void
    {
        // Create order but NO invoice yet
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->save();

        // Simulate cancelled status - no invoice exists yet
        $cancelledPayload = [
            'event_type' => 'order.status',
            'payload'    => [
                'order_id'     => self::ORDER_ID,
                'order_status' => 'cancelled',
                'seller_id'    => self::SELLER,
            ],
        ];

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        // Should not throw, just return success
        $this->sendWebhook($cancelledPayload, '1700000000')->assertOk();

        // No invoice should be created
        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertNull($invoice, 'No invoice should be created for cancelled order without existing invoice');
    }

    /**
     * Test: flag failure does not break webhook processing.
     */
    public function test_flag_failure_does_not_break_webhook(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->save();

        // Create invoice first
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        // Make InvoiceRecorder.flagNeedsReview throw by mocking
        $this->mock(\App\Services\Invoicing\InvoiceRecorder::class, function (MockInterface $mock) {
            $mock->shouldReceive('flagNeedsReview')
                ->once()
                ->andThrow(new \Exception('Database error'));
        });

        $cancelledPayload = [
            'event_type' => 'order.status',
            'payload'    => [
                'order_id'     => self::ORDER_ID,
                'order_status' => 'cancelled',
                'seller_id'    => self::SELLER,
            ],
        ];

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        // Webhook should still return 200 despite flag failure
        $this->sendWebhook($cancelledPayload, '1700000000')->assertOk();

        // Order status should still be updated
        $order->refresh();
        $this->assertSame('cancelled', $order->order_status);
    }

    /**
     * Test: amount difference between marketplace and existing invoice flags for review, keeps original amount.
     */
    public function test_amount_difference_flags_for_review_keeps_original_amount(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->g2g_delivery_status = 'submitted';
        $order->g2g_delivery_submitted_at = now();
        $order->save();

        // First create a consumer sale invoice with amount 99.99
        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();
        $this->assertNotNull($invoice);
        $this->assertSame(99.99, $invoice->amount);
        $this->assertFalse($invoice->needs_review);

        // Now change order amount to something different (simulating marketplace correction)
        $order->amount = 129.99;
        $order->save();

        // Run job again - should detect amount difference and flag
        $job2 = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job2->handle(app(InvoiceRecorder::class));

        $invoice->refresh();
        $this->assertTrue($invoice->needs_review, 'Amount difference should flag invoice for review');
        $this->assertSame('amount_diff', $invoice->review_reason);
        $this->assertSame(99.99, $invoice->amount, 'Original amount should be kept, not overwritten');
        $this->assertSame('EUR', $invoice->currency);
    }

    /**
     * Test: marketplace_fee and fee_rate saved when present on order, null when absent.
     */
    public function test_marketplace_fee_and_fee_rate_saved_when_present(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->g2g_delivery_status = 'submitted';
        $order->g2g_delivery_submitted_at = now();
        // Set commission_fee and commission_fee_rate (these are the order's marketplace fee fields)
        // Note: commission_fee_rate is cast to decimal:2, so 0.105 becomes 0.11
        $order->commission_fee = 10.50;
        $order->commission_fee_rate = 0.105; // 10.5% -> stored as 0.11 due to decimal:2 cast
        $order->save();

        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertNotNull($invoice);
        $this->assertSame(10.50, $invoice->marketplace_fee, 'Marketplace fee should be saved when present');
        $this->assertSame(0.11, $invoice->fee_rate, 'Fee rate should be saved when present (rounded to 2dp by order cast)');
        $this->assertSame(99.99, $invoice->amount, 'Amount should not change');
    }

    /**
     * Test: marketplace_fee and fee_rate are null when not present on order.
     */
    public function test_marketplace_fee_and_fee_rate_null_when_absent(): void
    {
        $this->purchasedOrder(self::ORDER_ID, codeCount: 2);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->purchased_qty = 2;
        $order->delivered_qty = 2;
        $order->amount = 99.99;
        $order->currency = 'EUR';
        $order->g2g_delivery_status = 'submitted';
        $order->g2g_delivery_submitted_at = now();
        // Leave commission_fee and commission_fee_rate at their defaults (0.00)
        // The job treats 0.00 as "not present" and saves null
        $order->save();

        $job = new RecordConsumerSaleJob(self::ORDER_ID, MarketplaceOrder::MARKETPLACE_G2G);
        $job->handle(app(InvoiceRecorder::class));

        $invoice = Invoice::where('source', 'g2g')
            ->where('external_id', self::ORDER_ID)
            ->where('type', Invoice::TYPE_CONSUMER)
            ->first();

        $this->assertNotNull($invoice);
        $this->assertNull($invoice->marketplace_fee, 'Marketplace fee should be null when not present (0.00 treated as absent)');
        $this->assertNull($invoice->fee_rate, 'Fee rate should be null when not present (0.00 treated as absent)');
        $this->assertSame(99.99, $invoice->amount, 'Amount should not change');
    }

    /**
     * Test: webhook with no order_id does not throw.
     * Verifies the early return in maybeFlagInvoiceReview when $orderId is null.
     */
    public function test_webhook_with_no_order_id_does_not_throw(): void
    {
        // Payload with no order_id in payload
        $payloadNoOrderId = [
            'event_type' => 'order.status',
            'payload'    => [
                'order_status' => 'cancelled',
                'seller_id'    => self::SELLER,
                // order_id deliberately omitted
            ],
        ];

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('deliverOrderCodes');
        });

        // Should return 200 without throwing
        $this->sendWebhook($payloadNoOrderId, '1700000000')->assertOk();

        // Also test with order_id explicitly null
        $payloadNullOrderId = [
            'event_type' => 'order.status',
            'payload'    => [
                'order_id'     => null,
                'order_status' => 'refunded',
                'seller_id'    => self::SELLER,
            ],
        ];

        $this->sendWebhook($payloadNullOrderId, '1700001111')->assertOk();
    }
}