<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\Settings;
use App\Models\WebhookEvent;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * Covers the plan's Phase 2a Step 2 requirement:
 * "Simulate duplicate webhook delivery — confirm only one Relograde purchase fires".
 *
 * This is the regression that cost the client real money, so the assertions are on
 * the number of times createOrder() is reached, not on any intermediate state.
 */
class G2GWebhookIdempotencyTest extends TestCase
{
    use FakesSuppliers;
    use RefreshDatabase;

    private const SECRET   = 'test-webhook-secret';
    private const HOOK_URL = 'https://digvault.test/api/webhooks/g2g/orders';
    private const SELLER   = 'seller-123';
    private const PRODUCT  = 'g2g-product-abc';

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_webhook_secret', 'value' => self::SECRET]);
        Settings::create(['key' => 'g2g_webhook_path', 'value' => self::HOOK_URL]);

        $product = Product::create([
            'slug' => 'relograde-test-product',
            'name' => 'Relograde Test Product',
        ]);

        // A routable offer: fulfilment is routed, so the offer is what says who can
        // supply this product and at what price.
        \App\Models\SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'relograde-test-product',
            'cost_price'      => 5.00,
            'cost_price_usd'  => 5.00,
            'currency'        => 'EUR',
            'stock_available' => true,
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'      => $product->id,
            'g2g_product_id'  => self::PRODUCT,
            'supplier_cost'   => 5.00,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // storeProfile() talks to G2G over raw cURL, so it has to be mocked rather
        // than faked at the HTTP layer.
        $this->mock(G2GService::class, function (MockInterface $mock) {
            $mock->shouldReceive('storeProfile')->andReturn([]);
        });
    }

    /** The core guarantee: two deliveries of one order buy exactly once. */
    public function test_duplicate_delivery_places_only_one_relograde_order(): void
    {
        $supplier = $this->supplier();

        $payload = $this->orderCreatedPayload('ORDER-DUPE-1');

        $this->sendWebhook($payload, '1700000000')->assertOk();
        $this->sendWebhook($payload, '1700000000')->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
        $this->assertSame(1, WebhookEvent::where('order_id', 'ORDER-DUPE-1')->count());
    }

    /**
     * A retry that carries a fresh signature timestamp gets a different event id, so
     * the webhook_events row does not catch it. The order level claim has to.
     */
    public function test_redelivery_with_new_timestamp_still_places_only_one_order(): void
    {
        $supplier = $this->supplier();

        $payload = $this->orderCreatedPayload('ORDER-DUPE-2');

        $this->sendWebhook($payload, '1700000000')->assertOk();
        $this->sendWebhook($payload, '1700009999')->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
        $this->assertSame(2, WebhookEvent::where('order_id', 'ORDER-DUPE-2')->count());
        $this->assertSame('purchased', MarketplaceOrder::where('order_id', 'ORDER-DUPE-2')->value('fulfillment_status'));
    }

    /**
     * A status event for an order we have never seen falls through to the create
     * path. That second route into the purchase must respect the same claim.
     */
    public function test_status_event_after_create_does_not_repurchase(): void
    {
        $supplier = $this->supplier();

        $this->sendWebhook($this->orderCreatedPayload('ORDER-DUPE-3'), '1700000000')->assertOk();

        $statusPayload = $this->orderCreatedPayload('ORDER-DUPE-3');
        $statusPayload['event_type'] = 'order.confirmed';
        $this->sendWebhook($statusPayload, '1700001111')->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    /** Distinct orders must still each be purchased — the guard must not over-block. */
    public function test_distinct_orders_are_each_purchased(): void
    {
        $supplier = $this->supplier();

        $this->sendWebhook($this->orderCreatedPayload('ORDER-A'), '1700000000')->assertOk();
        $this->sendWebhook($this->orderCreatedPayload('ORDER-B'), '1700000001')->assertOk();

        $this->assertSame(2, $supplier->orderCalls);
    }

    /** An unsigned request must never reach the purchase path or the events table. */
    public function test_invalid_signature_is_rejected_and_not_recorded(): void
    {
        $supplier = $this->supplier();

        $this->postJson('/api/webhooks/g2g/orders', $this->orderCreatedPayload('ORDER-BAD'), [
            'g2g-signature' => 'not-a-real-signature',
            'g2g-timestamp' => '1700000000',
        ])->assertStatus(401);

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertSame(0, WebhookEvent::count());
    }

    /** The supplier orders route to, counting what it was actually asked to buy. */
    private function supplier(): object
    {
        return $this->fakeSupplier('relograde');
    }

    private function orderCreatedPayload(string $orderId): array
    {
        return [
            'event_type' => 'order.confirmed',
            'payload'    => [
                'order_id'          => $orderId,
                'seller_id'         => self::SELLER,
                'buyer_id'          => 'buyer-1',
                'order_status'      => 'paid',
                'amount'            => 10.00,
                'unit_price'        => 10.00,
                'purchased_qty'     => 1,
                'product_id'        => self::PRODUCT,
                'offer_id'          => 'offer-1',
                'checkout_currency' => 'EUR',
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
}
