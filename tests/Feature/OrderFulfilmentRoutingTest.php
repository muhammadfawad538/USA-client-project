<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Models\Product;
use App\Models\Settings;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use App\Services\Suppliers\Data\SupplierOrderResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * Which supplier an incoming order is actually bought from.
 *
 * Until now the answer was always Relograde, whatever the catalogue said. With four
 * suppliers feeding one product that meant paying more than we had to, and one
 * supplier being down meant the order simply failed even when another had stock.
 *
 * The rule that governs fallback is a money rule, not a convenience one: fall back
 * on a refusal, never on silence. A supplier that answers "no" definitely did not
 * charge us. A supplier that never answered may already have taken the money, and
 * buying the same item elsewhere would pay twice for one sale.
 */
class OrderFulfilmentRoutingTest extends TestCase
{
    use FakesSuppliers;
    use RefreshDatabase;

    private const SECRET   = 'test-webhook-secret';
    private const HOOK_URL = 'https://digvault.test/api/webhooks/g2g/orders';
    private const SELLER   = 'seller-123';
    private const PRODUCT  = 'g2g-product-abc';

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_webhook_secret', 'value' => self::SECRET]);
        Settings::create(['key' => 'g2g_webhook_path', 'value' => self::HOOK_URL]);

        $this->mock(G2GService::class, fn (MockInterface $m) => $m->shouldReceive('storeProfile')->andReturn([]));

        $this->product = Product::create([
            'slug'           => 'amazon-50-eur',
            'name'           => 'Amazon 50 EUR',
            'price_incl_vat' => 45.00,
            'price_currency' => 'eur',
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'     => $this->product->id,
            'g2g_product_id' => self::PRODUCT,
            'supplier_cost'  => 45.00,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    private function offer(string $supplierKey, float $cost, string $currency = 'EUR'): SupplierProductOffer
    {
        return SupplierProductOffer::create([
            'product_id'      => $this->product->id,
            'supplier_key'    => $supplierKey,
            'supplier_sku'    => $supplierKey.'-sku',
            'cost_price'      => $cost,
            'cost_price_usd'  => $cost,
            'currency'        => $currency,
            'stock_available' => true,
        ]);
    }

    private function sendOrder(string $orderId = 'ORDER-1', array $overrides = [])
    {
        $payload = [
            'event_type' => 'order.confirmed',
            'payload'    => array_merge([
                'order_id'          => $orderId,
                'seller_id'         => self::SELLER,
                'order_status'      => 'paid',
                'amount'            => 60.00,
                'unit_price'        => 60.00,
                'purchased_qty'     => 1,
                'product_id'        => self::PRODUCT,
                'checkout_currency' => 'EUR',
            ], $overrides),
        ];

        $timestamp = '1700000000';

        return $this->postJson('/api/webhooks/g2g/orders', $payload, [
            'g2g-signature' => hash_hmac('sha256', self::HOOK_URL.self::SELLER.$timestamp, self::SECRET),
            'g2g-timestamp' => $timestamp,
        ]);
    }

    private function order(string $id = 'ORDER-1'): ?MarketplaceOrder
    {
        return MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, $id)->first();
    }

    // ------------------------------------------------------- least cost wins

    public function test_the_cheapest_supplier_gets_the_order(): void
    {
        $this->offer('relograde', 45.00);
        $this->offer('zendit', 41.00);
        $this->offer('keybin', 43.00);

        $expensive = $this->fakeSupplier('relograde');
        $cheapest  = $this->fakeSupplier('zendit');
        $middle    = $this->fakeSupplier('keybin');

        $this->sendOrder()->assertOk();

        $this->assertSame(1, $cheapest->orderCalls);
        $this->assertSame(0, $middle->orderCalls);
        $this->assertSame(0, $expensive->orderCalls);
        $this->assertSame('zendit', $this->order()->fulfillment_supplier);
    }

    /** An out of stock offer is not a price, however cheap it is. */
    public function test_an_out_of_stock_offer_is_not_routed_to(): void
    {
        $this->offer('zendit', 41.00)->update(['stock_available' => false]);
        $this->offer('relograde', 45.00);

        $cheapButEmpty = $this->fakeSupplier('zendit');
        $inStock       = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(0, $cheapButEmpty->orderCalls);
        $this->assertSame(1, $inStock->orderCalls);
    }

    /** Nor is a paused one, which is how an unpriceable offer is kept out. */
    public function test_a_paused_offer_is_not_routed_to(): void
    {
        $this->offer('zendit', 41.00)->update(['is_paused' => true, 'paused_reason' => 'No currency stated.']);
        $this->offer('relograde', 45.00);

        $paused = $this->fakeSupplier('zendit');
        $live   = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(0, $paused->orderCalls);
        $this->assertSame(1, $live->orderCalls);
    }

    // ------------------------------------------------------------- fallback

    /**
     * A refusal is safe to fall back from: the supplier said no, so nothing was
     * charged, and the customer still gets what they paid for.
     */
    public function test_a_refusal_falls_through_to_the_next_supplier(): void
    {
        $this->offer('zendit', 41.00);
        $this->offer('relograde', 45.00);

        $refuses = $this->fakeRefusingSupplier('zendit', 'out of stock');
        $accepts = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(1, $refuses->orderCalls);
        $this->assertSame(1, $accepts->orderCalls);
        $this->assertSame('purchased', $this->order()->fulfillment_status);
        $this->assertSame('relograde', $this->order()->fulfillment_supplier);
    }

    /** Every supplier refusing means nothing was bought, so the order stays retryable. */
    public function test_an_order_every_supplier_refuses_is_held_and_keeps_no_claim(): void
    {
        $this->offer('zendit', 41.00);
        $this->offer('relograde', 45.00);

        $this->fakeRefusingSupplier('zendit');
        $this->fakeRefusingSupplier('relograde');

        $this->sendOrder()->assertOk();

        $order = $this->order();

        $this->assertSame('held', $order->fulfillment_status);
        $this->assertNull($order->fulfillment_claimed_at, 'Nothing was bought, so a retry must be possible');
    }

    // -------------------------------------------------------------- silence

    /**
     * The rule that protects the money.
     *
     * A supplier that never answered may already have charged us. Routing stops
     * there rather than buying the same item from someone else, and the claim stays
     * so no retry can quietly pay twice.
     */
    public function test_silence_stops_routing_rather_than_falling_through(): void
    {
        $this->offer('zendit', 41.00);
        $this->offer('relograde', 45.00);

        $silent = $this->fakeSilentSupplier('zendit', 'connection timed out');
        $next   = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(1, $silent->orderCalls);
        $this->assertSame(0, $next->orderCalls, 'A second purchase must not be attempted after silence');

        $order = $this->order();

        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertNotNull($order->fulfillment_claimed_at, 'The claim stays, so nothing retries into a double spend');
        $this->assertSame('zendit', $order->fulfillment_supplier);
    }

    // ------------------------------------------------------------ recording

    /** What the winning supplier delivered is recorded against the order. */
    public function test_the_delivery_is_recorded_against_the_winning_supplier(): void
    {
        $this->offer('zendit', 41.00);

        $this->fakeSupplier('zendit', fn () => SupplierOrderResult::success('ZEN-77', ['KEY-ABC']));

        $this->sendOrder()->assertOk();

        $delivery = OrderDelivery::forOrder('g2g', 'ORDER-1')->first();

        $this->assertNotNull($delivery);
        $this->assertSame('KEY-ABC', $delivery->delivery_value);
        $this->assertSame('zendit', $delivery->supplier_key);
        $this->assertSame('ZEN-77', $delivery->supplier_reference);
        $this->assertSame('ZEN-77', $this->order()->fulfillment_reference);
    }

    // -------------------------------------------- Relograde EUR wallet only

    /**
     * The client's instruction: every Relograde purchase draws from the EUR wallet,
     * whatever currency the product is quoted in -- Relograde converts on its own
     * side. So a USD-quoted Relograde offer is a normal candidate (the connector pays
     * in EUR; see SupplierArchitectureTest), and the cheapest one wins.
     */
    public function test_a_usd_relograde_offer_is_routed_to_and_paid_from_the_eur_wallet(): void
    {
        $this->offer('relograde', 30.00, 'USD');
        $this->offer('zendit', 41.00, 'USD');

        $this->fakeSupplier('zendit');
        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame('purchased', $this->order()->fulfillment_status);
        $this->assertSame('relograde', $this->order()->fulfillment_supplier);
        $this->assertSame(1, $supplier->orderCalls);
    }

    /** A EUR Relograde offer is unaffected and still routes normally. */
    public function test_a_eur_relograde_offer_is_still_routed_to(): void
    {
        $this->offer('relograde', 30.00, 'EUR');
        $this->offer('zendit', 41.00, 'USD');

        $supplier = $this->fakeSupplier('relograde');
        $this->fakeSupplier('zendit');

        $this->sendOrder()->assertOk();

        $this->assertSame('purchased', $this->order()->fulfillment_status);
        $this->assertSame('relograde', $this->order()->fulfillment_supplier);
        $this->assertSame(1, $supplier->orderCalls);
    }

    /** The client's "no stock" order: only a USD Relograde offer exists, and it is now bought. */
    public function test_an_order_with_only_a_usd_relograde_offer_is_bought(): void
    {
        $this->offer('relograde', 30.00, 'USD');
        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame('purchased', $this->order()->fulfillment_status);
        $this->assertSame(1, $supplier->orderCalls);
    }

    /** A product nothing supplies is held, not silently dropped. */
    public function test_a_product_with_no_offers_is_held(): void
    {
        $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame('held', $this->order()->fulfillment_status);
        $this->assertStringContainsString('No supplier', $this->order()->fulfillment_error);
    }

    /** The order id reaches the supplier, which is what makes a purchase traceable. */
    public function test_the_marketplace_order_is_passed_to_the_supplier(): void
    {
        $this->offer('zendit', 41.00);

        $supplier = $this->fakeSupplier('zendit');

        $this->sendOrder('ORDER-TRACE')->assertOk();

        $this->assertSame('G2G-ORDER-TRACE', $supplier->orders[0]['key']);
        $this->assertSame('ORDER-TRACE', $supplier->orders[0]['context']['order_id']);
    }

    // ------------------------------------------------- quantity must match

    /**
     * Case A: supplier refuses because of insufficient stock for full quantity.
     * Whole order is held with INSUFFICIENT_STOCK, claim released, retry allowed.
     */
    public function test_supplier_refuses_insufficient_stock_holds_whole_order(): void
    {
        $this->offer('relograde', 45.00);
        $this->fakeRefusingSupplier('relograde', 'insufficient stock');

        $this->sendOrder()->assertOk();

        $order = $this->order();

        $this->assertSame('held', $order->fulfillment_status);
        $this->assertSame('INSUFFICIENT_STOCK', $order->fulfillment_hold_code);
        $this->assertNull($order->fulfillment_claimed_at, 'Claim released so retry is possible');
        $this->assertStringContainsString('insufficient stock', $order->fulfillment_error);
    }

    /**
     * Case A variant: supplier returns "not enough stock" message.
     */
    public function test_supplier_refuses_not_enough_stock_holds_whole_order(): void
    {
        $this->offer('relograde', 45.00);
        $this->fakeRefusingSupplier('relograde', 'not enough stock');

        $this->sendOrder()->assertOk();

        $order = $this->order();

        $this->assertSame('held', $order->fulfillment_status);
        $this->assertSame('INSUFFICIENT_STOCK', $order->fulfillment_hold_code);
        $this->assertNull($order->fulfillment_claimed_at);
    }

    /**
     * Case B: supplier appeared successful (returned success) but delivered fewer codes than ordered.
     * Status unknown, QUANTITY_MISMATCH, claim kept, no retry.
     */
    public function test_supplier_delivers_fewer_codes_than_ordered_unknown_quantity_mismatch(): void
    {
        $this->offer('relograde', 45.00);
        // Supplier returns success but only 2 codes for a quantity of 5 order
        $this->fakeSupplier('relograde', fn () => \App\Services\Suppliers\Data\SupplierOrderResult::success('RELO-123', ['CODE-1', 'CODE-2']));

        $this->sendOrder('ORDER-1', ['purchased_qty' => 5])->assertOk();

        $order = $this->order();

        $this->assertSame('unknown', $order->fulfillment_status, 'Must be unknown, not held');
        $this->assertSame('QUANTITY_MISMATCH', $order->fulfillment_hold_code);
        $this->assertNotNull($order->fulfillment_claimed_at, 'Claim kept - no retry allowed');
        $this->assertStringContainsString('Delivered count (2) does not match ordered quantity (5)', $order->fulfillment_error);
    }

    /**
     * Case B variant: supplier delivered more codes than ordered.
     */
    public function test_supplier_delivers_more_codes_than_ordered_unknown_quantity_mismatch(): void
    {
        $this->offer('relograde', 45.00);
        // Supplier returns 7 codes for a quantity of 5 order
        $this->fakeSupplier('relograde', fn () => \App\Services\Suppliers\Data\SupplierOrderResult::success('RELO-123', ['CODE-1', 'CODE-2', 'CODE-3', 'CODE-4', 'CODE-5', 'CODE-6', 'CODE-7']));

        $this->sendOrder('ORDER-1', ['purchased_qty' => 5])->assertOk();

        $order = $this->order();

        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertSame('QUANTITY_MISMATCH', $order->fulfillment_hold_code);
        $this->assertNotNull($order->fulfillment_claimed_at, 'Claim kept - no retry allowed');
        $this->assertStringContainsString('Delivered count (7) does not match ordered quantity (5)', $order->fulfillment_error);
    }

    /**
     * Case B exact: supplier delivered exactly the ordered quantity.
     * Should be purchased normally.
     */
    public function test_supplier_delivers_exact_quantity_purchased_normally(): void
    {
        $this->offer('relograde', 45.00);
        $this->fakeSupplier('relograde', fn () => \App\Services\Suppliers\Data\SupplierOrderResult::success('RELO-123', ['CODE-1', 'CODE-2', 'CODE-3', 'CODE-4', 'CODE-5']));

        $this->sendOrder('ORDER-1', ['purchased_qty' => 5])->assertOk();

        $order = $this->order();

        $this->assertSame('purchased', $order->fulfillment_status);
        $this->assertNull($order->fulfillment_hold_code);
        $this->assertNull($order->fulfillment_held_at);
    }

    /**
     * Throttle/config errors keep UNKNOWN code - do not become INSUFFICIENT_STOCK.
     */
    public function test_throttle_error_keeps_unknown_code(): void
    {
        $this->offer('relograde', 45.00);
        $this->fakeSilentSupplier('relograde', 'rate limited by supplier');

        $this->sendOrder()->assertOk();

        $order = $this->order();

        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertSame('SUPPLIER_SILENCE', $order->fulfillment_hold_code, 'Throttle/silence must stay SUPPLIER_SILENCE, not INSUFFICIENT_STOCK');
    }

    /**
     * Config error (no offers) keeps NO_SUPPLIER_SLUG code.
     */
    public function test_no_offers_keeps_no_supplier_slug_code(): void
    {
        // No offers registered at all
        $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $order = $this->order();

        $this->assertSame('held', $order->fulfillment_status);
        $this->assertSame('NO_SUPPLIER_SLUG', $order->fulfillment_hold_code);
    }
}
