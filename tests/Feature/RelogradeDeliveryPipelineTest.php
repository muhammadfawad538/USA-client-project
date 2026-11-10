<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\Settings;
use App\Models\SupplierProductOffer;
use App\Models\User;
use App\Services\G2GService;
use App\Services\Suppliers\Connectors\RelogradeConnector;
use App\Services\Suppliers\Data\SupplierOrderResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * The failures the client hit on live orders: a Relograde purchase that was paid for
 * but whose code was not found, a reconciled code that never reached G2G, and orders
 * left unlinked from their supplier purchase. No real request is made anywhere here.
 */
class RelogradeDeliveryPipelineTest extends TestCase
{
    use FakesSuppliers;
    use RefreshDatabase;

    private const SECRET   = 'test-webhook-secret';
    private const HOOK_URL = 'https://digvault.test/api/webhooks/g2g/orders';
    private const SELLER   = 'seller-123';
    private const PRODUCT  = 'g2g-product-abc';

    // ------------------------------------------------ Relograde's response shape

    public function test_codes_in_order_lines_are_read(): void
    {
        $items = RelogradeConnector::extractDeliveries([
            'items' => [['orderLines' => [['voucherCode' => 'ABCD-EFGH', 'voucherSerial' => 'S1']]]],
        ]);

        $this->assertCount(1, $items);
        $this->assertSame('ABCD-EFGH', $items[0]->value);
    }

    public function test_a_reward_link_token_is_never_taken_for_a_code(): void
    {
        $items = RelogradeConnector::extractDeliveries([
            'items' => [['orderLines' => [['token' => '10562947lu6Mn6XcHCj0yghj5IHIBnkSggJq9y', 'voucherSerial' => 'NAAWMTYTUKXKX7FD']]]],
        ]);

        $this->assertSame([], $items);
    }

    public function test_the_serial_is_kept_beside_the_code(): void
    {
        $items = RelogradeConnector::extractDeliveries([
            'items' => [['orderLines' => [['voucherCode' => '3086462610823909695', 'voucherSerial' => 'NAAWMTYTUKXKX7FD', 'token' => 'linktoken']]]],
        ]);

        $this->assertSame('3086462610823909695', $items[0]->value);
        $this->assertSame('NAAWMTYTUKXKX7FD', $items[0]->meta['serial']);
    }

    public function test_when_resolve_has_only_a_link_token_the_real_code_is_fetched(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/order/resolve/')) {
                return Http::response(['trx' => 'RELO-3', 'items' => [['orderLines' => [['token' => 'linktoken']]]]], 200);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/order/RELO-3')) {
                return Http::response(['trx' => 'RELO-3', 'items' => [['orderLines' => [['voucherCode' => 'REAL-CODE', 'voucherSerial' => 'SER-1', 'token' => 'linktoken']]]]], 200);
            }

            return Http::response(['trx' => 'RELO-3'], 200);
        });

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-TOKEN-1', ['currency' => 'eur']);

        $this->assertSame(['REAL-CODE'], $result->deliveredValues());
    }

    public function test_the_upload_reference_is_the_serial_when_there_is_one(): void
    {
        $withSerial = new \App\Models\OrderDelivery(['delivery_meta' => ['serial' => 'NAAWMTYTUKXKX7FD']]);
        $withSerial->id = 7;
        $without = new \App\Models\OrderDelivery(['delivery_meta' => null]);
        $without->id = 8;

        $this->assertSame('NAAWMTYTUKXKX7FD', \App\Services\Fulfilment\G2GDeliverySubmitter::referenceFor($withSerial));
        $this->assertSame('8', \App\Services\Fulfilment\G2GDeliverySubmitter::referenceFor($without));
    }

    public function test_every_purchase_is_paid_from_the_eur_wallet_whatever_the_sale_currency(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        $sent = [];
        Http::fake(function ($request) use (&$sent) {
            if ($request->method() === 'POST') {
                $sent = $request->data();
            }

            return str_contains($request->url(), '/order/resolve/')
                ? Http::response(['trx' => 'RELO-1', 'items' => [['orderLines' => [['voucherCode' => 'K-1']]]]], 200)
                : Http::response(['trx' => 'RELO-1'], 200);
        });

        $result = (new RelogradeConnector())->placeOrder('mobile-legends-usd', 1, 'G2G-EUR-1', ['currency' => 'usd']);

        $this->assertSame('eur', $sent['paymentCurrency']);
        $this->assertSame('EUR', $result->chargedCurrency);
        $this->assertSame(['K-1'], $result->deliveredValues());
    }

    public function test_when_resolve_returns_no_code_the_finished_order_is_fetched(): void
    {
        config(['services.live_guard.supplier_orders' => true]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/order/resolve/')) {
                return Http::response(['trx' => 'RELO-2', 'state' => 'finished'], 200);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/order/RELO-2')) {
                return Http::response(['trx' => 'RELO-2', 'items' => [['orderLines' => [['voucherCode' => 'FETCHED-1']]]]], 200);
            }

            return Http::response(['trx' => 'RELO-2'], 200);
        });

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'G2G-FETCH-1', ['currency' => 'eur']);

        $this->assertTrue($result->successful());
        $this->assertSame(['FETCHED-1'], $result->deliveredValues());
    }

    // ------------------------------------------------------- order-level flows

    private function seedProductAndOffer(): void
    {
        Settings::create(['key' => 'g2g_webhook_secret', 'value' => self::SECRET]);
        Settings::create(['key' => 'g2g_webhook_path', 'value' => self::HOOK_URL]);

        $product = Product::create(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'price_incl_vat' => 45.00, 'price_currency' => 'eur']);

        SupplierProductOffer::create([
            'product_id' => $product->id, 'supplier_key' => 'relograde', 'supplier_sku' => 'relograde-sku',
            'cost_price' => 40.00, 'cost_price_usd' => 40.00, 'currency' => 'USD', 'stock_available' => true,
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id' => $product->id, 'g2g_product_id' => self::PRODUCT, 'supplier_cost' => 45.00,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function confirm(string $orderId = 'ORDER-1')
    {
        $timestamp = '1700000000';

        return $this->postJson('/api/webhooks/g2g/orders', [
            'event_type' => 'order.confirmed',
            'payload'    => [
                'order_id' => $orderId, 'seller_id' => self::SELLER, 'order_status' => 'paid', 'amount' => 60.00,
                'unit_price' => 60.00, 'purchased_qty' => 1, 'product_id' => self::PRODUCT, 'checkout_currency' => 'EUR',
            ],
        ], [
            'g2g-signature' => hash_hmac('sha256', self::HOOK_URL.self::SELLER.$timestamp, self::SECRET),
            'g2g-timestamp' => $timestamp,
        ]);
    }

    /** G2G asked for delivery while the purchase was still running; the code is sent once it finishes. */
    public function test_code_is_sent_to_g2g_when_the_delivery_request_came_before_the_purchase_finished(): void
    {
        Queue::fake();
        $this->seedProductAndOffer();
        $this->fakeSupplier('relograde');

        $this->mock(G2GService::class, function (MockInterface $m) {
            $m->shouldReceive('storeProfile')->andReturn([]);
            $m->shouldReceive('deliverOrderCodes')->once()->with('ORDER-1', 'DLV-9', \Mockery::type('array'))->andReturn([]);
        });

        MarketplaceOrder::create(['marketplace' => 'g2g', 'order_id' => 'ORDER-1', 'purchased_qty' => 1]);
        MarketplaceOrder::reference('g2g', 'ORDER-1')->update(['g2g_delivery_id' => 'DLV-9']);

        $this->confirm()->assertOk();

        $order = MarketplaceOrder::reference('g2g', 'ORDER-1')->first();
        $this->assertSame('purchased', $order->fulfillment_status);
        $this->assertSame('submitted', $order->g2g_delivery_status);
    }

    /** A supplier that went quiet after creating the order leaves its transaction id on the order. */
    public function test_a_stalled_purchase_keeps_the_supplier_transaction_id(): void
    {
        $this->seedProductAndOffer();
        $this->mock(G2GService::class, fn (MockInterface $m) => $m->shouldReceive('storeProfile')->andReturn([]));
        $this->fakeSupplier('relograde', fn () => SupplierOrderResult::unknown('resolve timed out', ['create_response' => ['trx' => 'RELOSTALL1']]));

        $this->confirm()->assertOk();

        $order = MarketplaceOrder::reference('g2g', 'ORDER-1')->first();
        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertSame('RELOSTALL1', $order->fulfillment_reference);
    }

    // ------------------------------------------------------------- reconcile

    private function reconcileOrder(?string $deliveryId): MarketplaceOrder
    {
        MarketplaceOrder::create(['marketplace' => 'g2g', 'order_id' => 'ORDER-R', 'purchased_qty' => 1, 'order_status' => 'paid']);
        MarketplaceOrder::reference('g2g', 'ORDER-R')->update([
            'fulfillment_status' => 'unknown', 'fulfillment_claimed_at' => now(),
            'fulfillment_supplier' => 'relograde', 'g2g_delivery_id' => $deliveryId,
        ]);

        return MarketplaceOrder::reference('g2g', 'ORDER-R')->first();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_reconciling_a_charged_order_sends_the_code_to_g2g(): void
    {
        Queue::fake();
        $this->mock(G2GService::class, fn (MockInterface $m) => $m->shouldReceive('deliverOrderCodes')->once()->andReturn([]));
        $order = $this->reconcileOrder('DLV-R');

        $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.orders.reconcile', $order->id), [
                'outcome' => 'charged', 'supplier_key' => 'relograde',
                'supplier_reference' => 'RELOH8C9SAMMKN1KW6M', 'codes' => 'BOUGHT-CODE',
            ])
            ->assertOk()
            ->assertJsonFragment(['message' => 'Recorded, and the code was sent to G2G.']);

        $this->assertSame('submitted', MarketplaceOrder::reference('g2g', 'ORDER-R')->first()->g2g_delivery_status);
    }

    public function test_reconciling_without_a_delivery_id_says_nothing_was_sent(): void
    {
        $this->mock(G2GService::class, fn (MockInterface $m) => $m->shouldReceive('deliverOrderCodes')->never());
        $order = $this->reconcileOrder(null);

        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.orders.reconcile', $order->id), [
                'outcome' => 'charged', 'supplier_key' => 'relograde',
                'supplier_reference' => 'RELOH8C9SAMMKN1KW6M', 'codes' => 'BOUGHT-CODE',
            ])
            ->assertOk();

        $this->assertStringContainsString('NOT sent to G2G', $response->json('message'));
    }

    public function test_a_g2g_failure_after_reconcile_is_reported_not_hidden(): void
    {
        $this->mock(G2GService::class, fn (MockInterface $m) => $m->shouldReceive('deliverOrderCodes')->andThrow(new \Exception('rejected')));
        $order = $this->reconcileOrder('DLV-R');

        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.orders.reconcile', $order->id), [
                'outcome' => 'charged', 'supplier_key' => 'relograde',
                'supplier_reference' => 'RELOH8C9SAMMKN1KW6M', 'codes' => 'BOUGHT-CODE',
            ])
            ->assertStatus(422);

        $this->assertStringContainsString('NOT sent to G2G', $response->json('message'));
    }
}
