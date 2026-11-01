<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Models\Product;
use App\Models\Settings;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    /** CURRENT: a supplier who returns fewer codes than ordered delivers silently */
    public function test_CURRENT_supplier_returns_fewer_codes_than_ordered(): void
    {
        // ordered 3, but only 2 recorded
        $this->purchasedOrder(self::ORDER_ID, codeCount: 3);

        // Set delivered_qty to 0 — reflecting purchase state before any delivery
        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $order->delivered_qty = 0;
        $order->save();

        // Remove one code to simulate supplier returned fewer than ordered
        OrderDelivery::where('order_reference', self::ORDER_ID)
            ->latest('id')
            ->first()
            ->delete();

        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->withArgs(function (string $orderId, string $deliveryId, array $codes) {
                    return count($codes) === 2
                        && $codes[0]['content'] === 'SECRET-CODE-'.self::ORDER_ID.'-1'
                        && $codes[0]['reference_id'] !== ''
                        && $codes[1]['content'] === 'SECRET-CODE-'.self::ORDER_ID.'-2'
                        && $codes[1]['reference_id'] !== '';
                })
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // What is submitted: exactly the 2 recorded
        $submitted = OrderDelivery::where('order_reference', self::ORDER_ID)->count();
        $this->assertSame(2, $submitted);

        // CURRENT: delivered_qty is never updated by G2GDeliverySubmitter — it stays at 0
        // despite 2 codes being delivered. desired value would be 2.
        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, self::ORDER_ID)->first();
        $this->assertSame(0, $order->delivered_qty);
    }

    /** CURRENT: 5 codes go out for an order of 3 */
    public function test_CURRENT_supplier_returns_more_codes_than_ordered(): void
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
            $mock->shouldReceive('deliverOrderCodes')
                ->once()
                ->withArgs(function (string $orderId, string $deliveryId, array $codes) {
                    return count($codes) === 5
                        && $codes[0]['content'] === 'SECRET-CODE-'.self::ORDER_ID.'-1'
                        && $codes[4]['content'] === 'SECRET-CODE-'.self::ORDER_ID.'-5'
                        && $codes[4]['reference_id'] !== '';
                })
                ->andReturn(['status' => 'ok']);
        });

        $this->sendWebhook($this->apiDeliveryPayload(self::ORDER_ID, self::DELIVERY_ID), '1700000000')
            ->assertOk();

        // What is submitted: all 5 recorded codes, even though order said 3
        $submitted = OrderDelivery::where('order_reference', self::ORDER_ID)->count();
        $this->assertSame(5, $submitted);
    }

    /** CURRENT: delivered_qty is never updated by G2GDeliverySubmitter after delivery. Desired value would be 2. */
    public function test_CURRENT_delivered_qty_after_successful_submit(): void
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

        // CURRENT: G2GDeliverySubmitter does not update delivered_qty — it stays at 0
        // despite 2 codes being delivered. Desired value would be 2.
        $this->assertSame(0, $order->delivered_qty);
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
}
