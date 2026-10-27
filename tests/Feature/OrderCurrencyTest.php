<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Models\Product;
use App\Models\Settings;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * The currency an order is recorded in.
 *
 * Reported by the client on 10 Aug: an order completing in AUD showed as USD or
 * EUR. Because invoices are generated from order history, a wrong currency converts
 * at a wrong rate and over-reports income.
 *
 * Three separate defects sat behind it. `checkout_currency` and `offer_currency`
 * were never persisted; the stored currency fell back to a hardcoded 'USD' with the
 * column itself defaulting to 'MYR'; and the supplier payment currency fell back
 * separately to 'eur' — so one order could be recorded in one currency and
 * purchased in another.
 */
class OrderCurrencyTest extends TestCase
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

        $this->mock(G2GService::class, fn (MockInterface $m) => $m->shouldReceive('storeProfile')->andReturn([]));
    }

    private function mapProduct(string $currency = 'aud'): void
    {
        $product = Product::create([
            'slug'           => 'test-card',
            'name'           => 'Test Card',
            'price_incl_vat' => 5.00,
            'price_currency' => $currency,
        ]);

        // A routable offer, because fulfilment is routed: the offer says who supplies
        // this and in what currency. zendit, not relograde -- this file tests paying
        // in whatever currency the order actually came in (AUD, GBP, ...), and
        // Relograde is now hard-restricted to its EUR wallet regardless of the
        // order's own currency (see SupplierRoutingEngine::rankedOffers()), so it
        // would be routed around for anything non-EUR here.
        \App\Models\SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'zendit',
            'supplier_sku'    => 'test-card',
            'cost_price'      => 5.00,
            'cost_price_usd'  => 5.00,
            'currency'        => strtoupper($currency),
            'stock_available' => true,
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => self::PRODUCT,
            'supplier_cost'  => 5.00,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    /**
     * The supplier orders route to.
     *
     * Wallet balances no longer gate the order here: routing skips a supplier whose
     * balance is known to be short and tries the next, which is covered in
     * SupplierWalletRoutingTest. These tests are about currency.
     */
    private function supplier(string $reference = 'RELO-1'): object
    {
        return $this->fakeSupplier(
            'zendit',
            fn () => \App\Services\Suppliers\Data\SupplierOrderResult::success($reference, ['CODE-1']),
        );
    }

    /** @param  array<string, string>  $currencyFields */
    private function sendOrder(string $orderId, array $currencyFields)
    {
        $payload = [
            'event_type' => 'order.confirmed',
            'payload'    => array_merge([
                'order_id'      => $orderId,
                'seller_id'     => self::SELLER,
                'order_status'  => 'paid',
                'amount'        => 10.00,
                'unit_price'    => 10.00,
                'purchased_qty' => 1,
                'product_id'    => self::PRODUCT,
            ], $currencyFields),
        ];

        $timestamp = '1700000000';
        $canonical = self::HOOK_URL.self::SELLER.$timestamp;

        return $this->postJson('/api/webhooks/g2g/orders', $payload, [
            'g2g-signature' => hash_hmac('sha256', $canonical, self::SECRET),
            'g2g-timestamp' => $timestamp,
        ]);
    }

    // -------------------------------------------------- recording the currency

    /** The reported bug, directly: an AUD order must be recorded as AUD. */
    public function test_an_aud_order_is_recorded_as_aud(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-AUD-1', ['checkout_currency' => 'AUD'])->assertOk();

        $order = MarketplaceOrder::where('order_id', 'ORDER-AUD-1')->first();

        $this->assertSame('AUD', $order->currency);
        $this->assertFalse((bool) $order->currency_unresolved);
    }

    /** The source field is stored, not discarded — it was previously never written. */
    public function test_the_marketplace_currency_fields_are_persisted(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-AUD-2', [
            'checkout_currency' => 'AUD',
            'offer_currency'    => 'USD',
        ])->assertOk();

        $order = MarketplaceOrder::where('order_id', 'ORDER-AUD-2')->first();

        $this->assertSame('AUD', $order->checkout_currency);
        $this->assertSame('USD', $order->offer_currency);
        $this->assertSame('AUD', $order->currency, 'What the buyer checked out in wins');
    }

    /** offer_currency is used when checkout_currency is absent, rather than a default. */
    public function test_it_falls_back_to_the_offer_currency_not_to_a_default(): void
    {
        $this->mapProduct('gbp');
        $this->supplier();

        $this->sendOrder('ORDER-GBP-1', ['offer_currency' => 'GBP'])->assertOk();

        $this->assertSame('GBP', MarketplaceOrder::where('order_id', 'ORDER-GBP-1')->value('currency'));
    }

    public function test_a_lowercase_currency_is_normalised(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-LOWER-1', ['checkout_currency' => 'aud'])->assertOk();

        $this->assertSame('AUD', MarketplaceOrder::where('order_id', 'ORDER-LOWER-1')->value('currency'));
    }

    // ------------------------------------------------ buying in that currency

    /**
     * The purchase must happen in the currency the sale happened in. This is the
     * half that cost money: the payment currency defaulted to 'eur' independently
     * of the recorded currency.
     */
    public function test_the_supplier_is_paid_in_the_order_currency(): void
    {
        $this->mapProduct();
        $supplier = $this->supplier();

        $this->sendOrder('ORDER-PAY-1', ['checkout_currency' => 'AUD'])->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
        $this->assertSame('aud', $supplier->orders[0]['context']['currency']);
    }

    /** Recorded currency and paid currency are the same currency, always. */
    public function test_the_recorded_and_paid_currencies_cannot_diverge(): void
    {
        $this->mapProduct('gbp');
        $supplier = $this->supplier();

        $this->sendOrder('ORDER-PAY-2', ['checkout_currency' => 'GBP'])->assertOk();

        $recorded = MarketplaceOrder::where('order_id', 'ORDER-PAY-2')->value('currency');

        $this->assertSame(1, $supplier->orderCalls);
        $this->assertSame($recorded, strtoupper($supplier->orders[0]['context']['currency']));
    }

    // ------------------------------------------------- when it is not stated

    /**
     * With no currency stated anywhere the order is flagged and nothing is bought.
     * Guessing would both misstate the invoice and spend real money on an assumption.
     */
    public function test_an_order_with_no_stated_currency_is_flagged_and_not_purchased(): void
    {
        $this->mapProduct();
        $supplier = $this->supplier();

        $this->sendOrder('ORDER-NONE-1', [])->assertOk();

        $order = MarketplaceOrder::where('order_id', 'ORDER-NONE-1')->first();

        $this->assertNull($order->currency, 'An unknown currency must read as unknown');
        $this->assertTrue((bool) $order->currency_unresolved);
        $this->assertSame(0, $supplier->orderCalls);
    }

    /** A malformed currency is not a currency. */
    public function test_a_malformed_currency_is_rejected(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-BAD-1', ['checkout_currency' => 'DOLLARS'])->assertOk();

        $this->assertTrue((bool) MarketplaceOrder::where('order_id', 'ORDER-BAD-1')->value('currency_unresolved'));
    }

    /** An empty string is absence, not a value to be trimmed into one. */
    public function test_an_empty_currency_is_treated_as_absent(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-EMPTY-1', ['checkout_currency' => '  '])->assertOk();

        $this->assertTrue((bool) MarketplaceOrder::where('order_id', 'ORDER-EMPTY-1')->value('currency_unresolved'));
    }

    /** A blank field is skipped in favour of the next one that is filled. */
    public function test_a_blank_field_falls_through_to_the_next(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-BLANK-1', [
            'checkout_currency' => '',
            'offer_currency'    => 'AUD',
        ])->assertOk();

        $this->assertSame('AUD', MarketplaceOrder::where('order_id', 'ORDER-BLANK-1')->value('currency'));
    }

    /** No hidden default survives anywhere in the flow. */
    public function test_no_order_ever_silently_becomes_usd_eur_or_myr(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-NONE-2', [])->assertOk();

        $currency = MarketplaceOrder::where('order_id', 'ORDER-NONE-2')->value('currency');

        $this->assertNotSame('USD', $currency);
        $this->assertNotSame('EUR', $currency);
        $this->assertNotSame('MYR', $currency, 'The old column default must not apply either');
    }

    /** An unresolved order is reported, not just skipped quietly. */
    public function test_an_unresolved_currency_is_reported(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-NONE-3', [])->assertOk();

        $log = DB::table('sync_logs')->where('type', 'order_purchase')->orderByDesc('id')->first();

        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('currency', strtolower($log->message));
    }

    // ---------------------------------------------------- delivery recording

    /** A successful purchase records what was delivered, against the order. */
    public function test_a_successful_order_records_its_deliveries(): void
    {
        $this->mapProduct();
        // The connector parses its own supplier's response, so the typed delivery is
        // what reaches the recorder now rather than a raw payload shape.
        $this->fakeSupplier(
            'zendit',
            fn () => \App\Services\Suppliers\Data\SupplierOrderResult::success('RELO-9', ['DELIVERED-KEY-1']),
        );

        $this->sendOrder('ORDER-DELIV-1', ['checkout_currency' => 'AUD'])->assertOk();

        $delivery = OrderDelivery::forOrder('g2g', 'ORDER-DELIV-1')->first();

        $this->assertNotNull($delivery, 'The delivered item must be recorded against the order');
        $this->assertSame('DELIVERED-KEY-1', $delivery->delivery_value);
        $this->assertSame('zendit', $delivery->supplier_key);
        $this->assertSame('RELO-9', $delivery->supplier_reference);
    }

    /** An order that was never purchased has nothing to deliver. */
    public function test_an_unpurchased_order_records_no_delivery(): void
    {
        $this->mapProduct();
        $this->supplier();

        $this->sendOrder('ORDER-DELIV-2', [])->assertOk();

        $this->assertSame(0, OrderDelivery::forOrder('g2g', 'ORDER-DELIV-2')->count());
    }
}
