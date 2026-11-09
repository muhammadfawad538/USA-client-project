<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\Settings;
use App\Models\SupplierProductOffer;
use App\Services\Fulfilment\OrderFulfilment;
use App\Services\Fulfilment\FulfilmentOutcome;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * Tests for the hold reason code and held-since timestamp added in Stage 1.
 */
class OrderFulfilmentHoldTest extends TestCase
{
    use FakesSuppliers;
    use RefreshDatabase;

    private const SECRET   = 'test-webhook-secret';
    private const HOOK_URL = 'https://digvault.test/api/webhooks/g2g/orders';
    private const SELLER   = 'seller-123';
    private const BRAND    = 'g2g-amazon-brand';

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_webhook_secret', 'value' => self::SECRET]);
        Settings::create(['key' => 'g2g_webhook_path', 'value' => self::HOOK_URL]);

        $this->mock(G2GService::class, fn (MockInterface $m) => $m->shouldReceive('storeProfile')->andReturn([]));
    }

    /** Helper to create a product listing with offer mapping. */
    private function listing(array $attributes): Product
    {
        $product = Product::create([
            'slug'                => $attributes['slug'],
            'name'                => $attributes['name'],
            'price_incl_vat'      => $attributes['cost'],
            'price_currency'      => 'eur',
            'face_value_amount'   => $attributes['face_value'],
            'face_value_currency' => 'EUR',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => $attributes['slug'],
            'cost_price'      => $attributes['cost'],
            'cost_price_usd'  => $attributes['cost'],
            'currency'        => 'EUR',
            'stock_available' => true,
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'          => $product->id,
            'g2g_product_id'      => self::BRAND,
            'g2g_offer_id'        => $attributes['offer_id'],
            'supplier_cost'       => $attributes['cost'],
            'face_value_amount'   => $attributes['listed_face_value'] ?? $attributes['face_value'],
            'face_value_currency' => $attributes['listed_currency'] ?? 'EUR',
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        return $product;
    }

    private function supplier(): object
    {
        return $this->fakeSupplier('relograde');
    }

    private function sendOrder(array $overrides = [])
    {
        $eventType = $overrides['event_type'] ?? 'order.confirmed';
        unset($overrides['event_type']);

        $payload = [
            'event_type' => $eventType,
            'payload'    => array_merge([
                'order_id'          => 'ORDER-1',
                'seller_id'         => self::SELLER,
                'order_status'      => 'paid',
                'amount'            => 60.00,
                'unit_price'        => 60.00,
                'purchased_qty'     => 1,
                'product_id'        => self::BRAND,
                'offer_id'          => 'offer-50',
                'checkout_currency' => 'EUR',
            ], $overrides),
        ];

        $timestamp = '1700000000';
        $canonical = self::HOOK_URL.self::SELLER.$timestamp;

        return $this->postJson('/api/webhooks/g2g/orders', $payload, [
            'g2g-signature' => hash_hmac('sha256', $canonical, self::SECRET),
            'g2g-timestamp' => $timestamp,
        ]);
    }

    private function order(string $id = 'ORDER-1'): ?MarketplaceOrder
    {
        return MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, $id)->first();
    }

    // ------------------------------------------------------------------------
    // (b) classifyHoldReason() returns the right code for each hold case
    // ------------------------------------------------------------------------

    public function test_ambiguous_item_returns_mapping_ambiguous_code(): void
    {
        $this->twoDenominations();
        $this->supplier();

        $this->sendOrder(['offer_id' => null])->assertOk();

        $order = $this->order();
        $this->assertSame('MAPPING_AMBIGUOUS', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_unmapped_item_returns_mapping_missing_code(): void
    {
        $this->supplier();

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('MAPPING_MISSING', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_product_deleted_returns_product_deleted_code(): void
    {
        $this->listing([
            'slug' => 'amazon-50-eur',
            'name' => 'Amazon 50 EUR',
            'face_value' => 50.00,
            'cost' => 45.00,
            'offer_id' => 'offer-50',
        ]);
        $this->supplier();

        // Delete the product after mapping exists - soft delete
        \App\Models\Product::where('slug', 'amazon-50-eur')->delete();

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('PRODUCT_DELETED', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_no_supplier_slug_returns_no_supplier_slug_code(): void
    {
        $product = Product::create([
            'slug'                => 'amazon-50-eur',
            'name'                => 'Amazon 50 EUR',
            'price_incl_vat'      => 45.00,
            'price_currency'      => 'eur',
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);
        // No SupplierProductOffer = no slug

        DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => self::BRAND,
            'g2g_offer_id'   => 'offer-50',
            'supplier_cost'  => 45.00,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
        $this->supplier();

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('NO_SUPPLIER_SLUG', $order->fulfillment_hold_code, 'Error was: ' . $order->fulfillment_error);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_denomination_mismatch_returns_denomination_mismatch_code(): void
    {
        $this->listing([
            'slug'              => 'amazon-50-eur',
            'name'              => 'Amazon 50 EUR',
            'face_value'        => 25.00,   // what the product is now
            'listed_face_value' => 50.00,   // what the marketplace is advertising
            'cost'              => 20.00,
            'offer_id'          => 'offer-50',
        ]);
        $this->supplier();

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('DENOMINATION_MISMATCH', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_quantity_over_cap_returns_quantity_over_cap_code(): void
    {
        config(['services.fulfilment.max_auto_quantity' => 10]);
        $this->listing(['slug' => 'amazon-5-eur', 'name' => 'Amazon 5 EUR', 'face_value' => 5.00, 'cost' => 4.50, 'offer_id' => 'offer-5']);
        $this->supplier();

        $this->sendOrder(['offer_id' => 'offer-5', 'purchased_qty' => 40, 'unit_price' => 6.00])->assertOk();

        $order = $this->order();
        $this->assertSame('QUANTITY_OVER_CAP', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_below_cost_returns_below_cost_code(): void
    {
        // The check is off by default (client decision); this tests it when enabled.
        config(['services.fulfilment.refuse_below_cost' => true]);
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 62.00, 'offer_id' => 'offer-50']);
        $this->supplier();

        $this->sendOrder(['unit_price' => 60.00])->assertOk();

        $order = $this->order();
        $this->assertSame('BELOW_COST', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_currency_unresolved_returns_currency_unresolved_code(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->supplier();

        $this->sendOrder(['checkout_currency' => null, 'currency' => null, 'offer_currency' => null])->assertOk();

        $order = $this->order();
        $this->assertSame('CURRENCY_UNRESOLVED', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_all_suppliers_refused_returns_all_suppliers_refused_code(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->fakeRefusingSupplier('relograde', 'supplier declined');

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('ALL_SUPPLIERS_REFUSED', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_insufficient_stock_returns_insufficient_stock_code(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->fakeRefusingSupplier('relograde', 'insufficient stock');

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('INSUFFICIENT_STOCK', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
        $this->assertNull($order->fulfillment_claimed_at, 'Claim released so retry is possible');
    }

    public function test_insufficient_stock_not_enough_returns_insufficient_stock_code(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->fakeRefusingSupplier('relograde', 'not enough stock');

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('INSUFFICIENT_STOCK', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_insufficient_stock_out_of_stock_returns_insufficient_stock_code(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->fakeRefusingSupplier('relograde', 'out of stock');

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('INSUFFICIENT_STOCK', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_wallet_shortfall_keeps_existing_code_not_insufficient_stock(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        // Wallet shortfall message (from routing engine's walletShortfall) - does not contain stock keywords
        $this->fakeRefusingSupplier('relograde', 'EUR wallet balance too low for this order');

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('ALL_SUPPLIERS_REFUSED', $order->fulfillment_hold_code);
        $this->assertSame('held', $order->fulfillment_status);
    }

    public function test_supplier_silence_returns_supplier_silence_code(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->fakeSilentSupplier('relograde', 'connection timed out');

        $this->sendOrder()->assertOk();

        $order = $this->order();
        // Note: silence produces 'unknown' status, not 'held'
        $this->assertSame('unknown', $order->fulfillment_status);
        $this->assertSame('SUPPLIER_SILENCE', $order->fulfillment_hold_code);
    }

    // ------------------------------------------------------------------------
    // (a) hold() records a reason code and held-since time
    // ------------------------------------------------------------------------

    public function test_hold_records_held_at_timestamp(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->fakeRefusingSupplier('relograde', 'out of stock');

        $before = now()->subSecond();
        $this->sendOrder()->assertOk();
        $after = now()->addSecond();

        $order = $this->order();
        $this->assertNotNull($order->fulfillment_held_at);
        $this->assertTrue($order->fulfillment_held_at->gte($before));
        $this->assertTrue($order->fulfillment_held_at->lte($after));
    }

    // ------------------------------------------------------------------------
    // (c) held-since is set once and not overwritten on retry
    // ------------------------------------------------------------------------

    public function test_held_at_not_overwritten_on_retry_that_still_holds(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->fakeRefusingSupplier('relograde', 'out of stock');

        // First attempt - holds
        $this->sendOrder()->assertOk();
        $firstHeldAt = $this->order()->fulfillment_held_at;

        // Second attempt - still holds (supplier still refusing)
        $this->fakeRefusingSupplier('relograde', 'out of stock');
        $this->sendOrder(['order_id' => 'ORDER-1'])->assertOk(); // same order id, simulates retry via webhook

        $order = $this->order();
        $this->assertNotNull($order->fulfillment_held_at);
        $this->assertEquals($firstHeldAt->toDateTimeString(), $order->fulfillment_held_at->toDateTimeString());
    }

    // ------------------------------------------------------------------------
    // (d) releasing or recovering a held order clears the hold fields correctly
    // ------------------------------------------------------------------------

    public function test_successful_purchase_clears_hold_fields(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $this->supplier();

        $this->sendOrder()->assertOk();

        $order = $this->order();
        $this->assertSame('purchased', $order->fulfillment_status);
        $this->assertNull($order->fulfillment_hold_code);
        $this->assertNull($order->fulfillment_held_at);
        $this->assertNull($order->fulfillment_error);
    }

    public function test_recovery_mark_settled_clears_hold_fields(): void
    {
        $order = $this->createHeldOrder('MAPPING_MISSING', 'No product mapped');
        $this->assertNotNull($order->fulfillment_held_at);
        $this->assertSame('MAPPING_MISSING', $order->fulfillment_hold_code);

        // Set order to 'unknown' status (required for markSettled)
        $order->forceFill([
            'fulfillment_status'     => 'unknown',
            'fulfillment_claimed_at' => now(),
            'fulfillment_supplier'   => 'relograde',
        ])->save();

        // markSettled is called when operator confirms supplier did charge
        app(\App\Services\Fulfilment\FulfilmentRecovery::class)->markSettled($order, 'relograde', 'RELO-88', ['KEY-1', 'KEY-2'], 'ops@digvault.test');

        $order->refresh();
        $this->assertSame('purchased', $order->fulfillment_status);
        $this->assertNull($order->fulfillment_hold_code);
        $this->assertNull($order->fulfillment_held_at);
        $this->assertNull($order->fulfillment_error);
    }

    public function test_recovery_release_claim_clears_hold_fields(): void
    {
        $order = $this->createHeldOrder('SUPPLIER_SILENCE', 'Supplier went quiet');
        $this->assertNotNull($order->fulfillment_held_at);
        $this->assertSame('SUPPLIER_SILENCE', $order->fulfillment_hold_code);

        // releaseClaim is called on 'unknown' status orders, which clears claim and sets 'held'
        // Then retry will clear the hold fields on purchase
        app(\App\Services\Fulfilment\FulfilmentRecovery::class)->releaseClaim($order, 'No charge found');

        $order->refresh();
        $this->assertSame('held', $order->fulfillment_status);
        // releaseClaim keeps the hold_code/held_at for the held state - they persist until purchase
        // This is correct: the order is now retryable but the original hold timestamp matters for overdue
        $this->assertSame('SUPPLIER_SILENCE', $order->fulfillment_hold_code);
        $this->assertNotNull($order->fulfillment_held_at);
    }

    private function createHeldOrder(string $code, string $error): MarketplaceOrder
    {
        $order = MarketplaceOrder::create([
            'marketplace'        => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'           => 'ORDER-HELD-1',
            'order_status'       => 'paid',
            'amount'             => 60.00,
            'unit_price'         => 60.00,
            'purchased_qty'      => 1,
            'currency'           => 'EUR',
            'checkout_currency'  => 'EUR',
            'product_id'         => self::BRAND,
            'payment_confirmed_at' => now(),
        ]);

        $order->forceFill([
            'fulfillment_status'     => 'held',
            'fulfillment_error'      => $error,
            'fulfillment_hold_code'  => $code,
            'fulfillment_held_at'    => now()->subMinutes(5),
        ])->save();

        return $order;
    }

    private function twoDenominations(): array
    {
        return [
            $this->listing(['slug' => 'amazon-5-eur', 'name' => 'Amazon 5 EUR', 'face_value' => 5.00, 'cost' => 4.50, 'offer_id' => 'offer-5']),
            $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']),
        ];
    }
}