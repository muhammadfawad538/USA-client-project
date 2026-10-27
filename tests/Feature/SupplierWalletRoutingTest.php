<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\Settings;
use App\Models\SupplierBalanceRecord;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * What happens when a supplier's wallet cannot pay for an order.
 *
 * This began as a Relograde-only check in the webhook, after the client hit the
 * exact case: 0.33 EUR in the wallet against a 5.02 EUR product. The old code asked
 * only whether the balance was above zero, attempted the order, and Relograde
 * refused it — after the customer had already paid on the marketplace.
 *
 * Now that orders route across suppliers the answer is better than refusing. An
 * underfunded wallet is a reason to buy from someone else, not a reason to fail a
 * sale that has already been paid for. The rule:
 *
 *   known shortfall   skip this supplier, try the next
 *   unknown or stale  try anyway, and let the supplier's own refusal be the backstop
 *
 * The second half matters as much as the first. Refusing to trade on the strength of
 * missing data would stop every order the moment the hourly balance check failed.
 */
class SupplierWalletRoutingTest extends TestCase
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
            'slug'           => 'aircash-5-eur-nl',
            'name'           => 'Aircash 5 EUR NL',
            'price_incl_vat' => 5.02,
            'price_currency' => 'eur',
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'     => $this->product->id,
            'g2g_product_id' => self::PRODUCT,
            'supplier_cost'  => 5.02,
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

    private function wallet(string $supplierKey, float $amount, string $currency = 'EUR', ?int $hoursAgo = 0): SupplierBalanceRecord
    {
        return SupplierBalanceRecord::create([
            'supplier_key' => $supplierKey,
            'currency'     => $currency,
            'amount'       => $amount,
            'is_sandbox'   => false,
            'checked_at'   => now()->subHours($hoursAgo ?? 0),
        ]);
    }

    private function sendOrder(string $orderId = 'ORDER-1', float $unitPrice = 10.00)
    {
        $payload = [
            'event_type' => 'order.confirmed',
            'payload'    => [
                'order_id'          => $orderId,
                'seller_id'         => self::SELLER,
                'order_status'      => 'paid',
                'amount'            => $unitPrice,
                'unit_price'        => $unitPrice,
                'purchased_qty'     => 1,
                'product_id'        => self::PRODUCT,
                'checkout_currency' => 'EUR',
            ],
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

    // ------------------------------------------------------- routing around

    /**
     * The improvement on the old behaviour.
     *
     * The cheapest supplier cannot pay, so the sale goes to the next one instead of
     * failing. The customer gets what they bought either way.
     */
    public function test_an_underfunded_supplier_is_skipped_for_the_next_one(): void
    {
        $this->offer('relograde', 5.02);
        $this->offer('zendit', 6.00);

        $this->wallet('relograde', 0.33);
        $this->wallet('zendit', 500.00);

        $cheapest = $this->fakeSupplier('relograde');
        $backup   = $this->fakeSupplier('zendit');

        $this->sendOrder()->assertOk();

        $this->assertSame(0, $cheapest->orderCalls, 'The underfunded wallet must not be attempted');
        $this->assertSame(1, $backup->orderCalls);
        $this->assertSame('purchased', $this->order()->fulfillment_status);
        $this->assertSame('zendit', $this->order()->fulfillment_supplier);
    }

    /** With nobody able to pay, the order is held rather than half-attempted. */
    public function test_an_order_is_held_when_no_wallet_can_cover_it(): void
    {
        $this->offer('relograde', 5.02);
        $this->wallet('relograde', 0.33);

        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertSame('held', $this->order()->fulfillment_status);
    }

    /** A held order keeps no claim, so it can be retried once the wallet is topped up. */
    public function test_a_held_order_can_be_retried_after_a_top_up(): void
    {
        $this->offer('relograde', 5.02);
        $this->wallet('relograde', 0.33);

        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();
        $this->assertNull($this->order()->fulfillment_claimed_at);

        SupplierBalanceRecord::query()->update(['amount' => 500.00]);

        // A fresh delivery of the same order, which the webhook guard treats as new
        // because the previous one released its claim.
        $this->sendOrder('ORDER-2')->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    // ---------------------------------------------------- funded and unknown

    public function test_a_funded_wallet_proceeds(): void
    {
        $this->offer('relograde', 5.02);
        $this->wallet('relograde', 500.00);

        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    /** Exactly enough is enough. */
    public function test_an_exact_balance_is_sufficient(): void
    {
        $this->offer('relograde', 5.02);
        $this->wallet('relograde', 5.02);

        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    /**
     * No reading at all is not the same as an empty wallet.
     *
     * If the balance check has never run, or has been failing, refusing to trade
     * would stop every order on the strength of missing data. The supplier's own
     * refusal is the backstop, and it costs nothing.
     */
    public function test_an_unknown_balance_does_not_block_an_order(): void
    {
        $this->offer('relograde', 5.02);

        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    /** Nor does a stale one, for the same reason. */
    public function test_a_stale_balance_does_not_block_an_order(): void
    {
        $this->offer('relograde', 5.02);
        $this->wallet('relograde', 0.33, hoursAgo: 48);

        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(1, $supplier->orderCalls, 'A day-old reading is not evidence of today\'s balance');
    }

    /** A wallet in a different currency says nothing about this order's currency. */
    public function test_a_balance_in_another_currency_is_not_applied(): void
    {
        $this->offer('relograde', 5.02, 'EUR');
        $this->wallet('relograde', 0.33, 'GBP');

        $supplier = $this->fakeSupplier('relograde');

        $this->sendOrder()->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    /** Quantity counts: one unit may be affordable where five are not. */
    public function test_quantity_is_accounted_for(): void
    {
        $this->offer('relograde', 5.02);
        $this->wallet('relograde', 10.00);

        $supplier = $this->fakeSupplier('relograde');

        $payload = [
            'event_type' => 'order.confirmed',
            'payload'    => [
                'order_id'          => 'ORDER-QTY',
                'seller_id'         => self::SELLER,
                'order_status'      => 'paid',
                'amount'            => 60.00,
                'unit_price'        => 20.00,
                'purchased_qty'     => 5,
                'product_id'        => self::PRODUCT,
                'checkout_currency' => 'EUR',
            ],
        ];

        $timestamp = '1700000000';

        $this->postJson('/api/webhooks/g2g/orders', $payload, [
            'g2g-signature' => hash_hmac('sha256', self::HOOK_URL.self::SELLER.$timestamp, self::SECRET),
            'g2g-timestamp' => $timestamp,
        ])->assertOk();

        $this->assertSame(0, $supplier->orderCalls, '5 x 5.02 is more than the 10.00 held');
        $this->assertSame('held', $this->order('ORDER-QTY')->fulfillment_status);
    }
}
