<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Services\Invoicing\TaxFxService;
use App\Services\Suppliers\Connectors\CodesWholesaleConnector;
use App\Services\Suppliers\Connectors\RelogradeConnector;
use App\Services\Suppliers\Data\SupplierOrderResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Suppliers do not get a currency invented for them either.
 *
 * The client reported the marketplace side — an AUD sale showing as USD. The same
 * defect existed on the supplier side and reaches the same figures: the currency a
 * supplier charged in is what the cost, the margin and the NZD on the invoice are
 * all built from.
 *
 * These assert behaviour rather than grep the source, because the point is what a
 * missing currency produces, not how the code is written.
 */
class SupplierCurrencyHonestyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        Settings::create(['key' => 'relograde_api_key', 'value' => 'test-key']);
        Settings::create(['key' => 'relograde_api_url', 'value' => 'https://relograde.test/api']);
    }

    // ------------------------------------------------------------ purchasing

    /**
     * Buying needs a currency. It used to default to 'eur', so an order whose
     * currency was never established was bought in euros regardless of what the
     * sale was actually in.
     */
    public function test_relograde_refuses_to_buy_without_a_currency(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        Http::fake(['*' => Http::response(['trx' => 'SHOULD-NOT-HAPPEN'], 200)]);

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'NO-CCY-1');

        $this->assertSame(SupplierOrderResult::STATUS_FAILED, $result->status);
        $this->assertStringContainsString('currency', strtolower($result->error));
        Http::assertNothingSent();
    }

    public function test_relograde_refuses_a_malformed_currency(): void
    {
        config(['services.live_guard.supplier_orders' => true]);
        Http::fake(['*' => Http::response(['trx' => 'SHOULD-NOT-HAPPEN'], 200)]);

        $result = (new RelogradeConnector())->placeOrder('slug', 1, 'BAD-CCY-1', ['currency' => 'DOLLARS']);

        $this->assertSame(SupplierOrderResult::STATUS_FAILED, $result->status);
        Http::assertNothingSent();
    }

    /**
     * The kill switch still comes first. A missing currency must not become a
     * softer refusal that hides an attempt to spend real money.
     */
    public function test_the_live_order_guard_is_checked_before_the_currency(): void
    {
        config(['services.live_guard.supplier_orders' => false]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/live supplier orders are disabled/');

        (new RelogradeConnector())->placeOrder('slug', 1, 'GUARD-FIRST-1');
    }

    // -------------------------------------------------- what the supplier charged

    /** A supplier that does not say what it charged in leaves it unknown. */
    public function test_codeswholesale_does_not_invent_the_charged_currency(): void
    {
        config([
            'services.live_guard.supplier_orders' => true,
            'services.codeswholesale.client_id'     => 'id',
            'services.codeswholesale.client_secret' => 'secret',
        ]);

        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'token'], 200),
            '*/v2/orders'   => Http::response(['orderId' => 'CW-1', 'totalPrice' => 17.90], 200),
        ]);

        $result = (new CodesWholesaleConnector())->placeOrder('cw-1', 1, 'CW-NO-CCY');

        $this->assertTrue($result->successful());
        $this->assertNull($result->chargedCurrency, 'An unstated charge currency must read as unknown');
    }

    // ------------------------------------------------------------- invoices

    /** A supplier invoice with no currency is not assigned one. */
    public function test_a_supplier_invoice_without_a_currency_is_left_unknown(): void
    {
        Http::fake(['*' => Http::response([
            ['trx' => 'RELO-1', 'createdAt' => now()->toIso8601String(), 'totalPrice' => 10.00],
        ], 200)]);

        $invoices = (new RelogradeConnector())->getInvoices(now()->subDay(), now()->addDay());

        $this->assertCount(1, $invoices);
        $this->assertNull($invoices[0]->currency);
    }

    /**
     * And an unknown currency is not converted. Converting it at an assumed rate is
     * precisely how income gets over-reported, which is what the client raised.
     */
    public function test_an_unknown_currency_is_never_converted_to_nzd(): void
    {
        $fx = app(TaxFxService::class);

        $this->assertNull($fx->toNzd(100.00, null));
        $this->assertNull($fx->toNzd(100.00, ''));
    }
}
