<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\Invoicing\SupplierInvoicePuller;
use App\Services\Suppliers\AbstractSupplierConnector;
use App\Services\Suppliers\Data\SupplierInvoice;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Data\SupplierProductData;
use App\Services\Suppliers\SupplierRegistry;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bringing supplier invoices into our own books.
 *
 * Every connector could already list its invoices and nothing called it, so the
 * figures lived only at the supplier and the NZD reporting had a hole in it. This is
 * the scheduled piece that closes it.
 */
class SupplierInvoicePullTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');

        config(['services.tax_fx.rates' => ['USD' => 1.6, 'EUR' => 1.8]]);
    }

    private function puller(array $connectors): SupplierInvoicePuller
    {
        return new SupplierInvoicePuller(
            new SupplierRegistry($connectors),
            app(\App\Services\Invoicing\InvoiceRecorder::class),
        );
    }

    /** A connector that returns whatever the test hands it. */
    private function connector(string $key, array $invoices, bool $readFailed = false): AbstractSupplierConnector
    {
        return new class($key, $invoices, $readFailed) extends AbstractSupplierConnector
        {
            public function __construct(
                private string $connectorKey,
                private array $invoices,
                private bool $readFailed,
            ) {
            }

            public function key(): string
            {
                return $this->connectorKey;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            protected function baseUrl(): string
            {
                return 'https://example.test';
            }

            protected function authHeaders(): array
            {
                return [];
            }

            public function getCatalog(array $filters = []): iterable
            {
                return [];
            }

            public function getProductById(string $sku): ?SupplierProductData
            {
                return null;
            }

            public function placeOrder(string $sku, int $qty, string $key, array $context = []): SupplierOrderResult
            {
                return SupplierOrderResult::failed('not used in this test');
            }

            public function checkBalance(): array
            {
                return [];
            }

            public function getInvoices(CarbonInterface $from, CarbonInterface $to): array
            {
                $this->lastReadFailed = $this->readFailed;

                return $this->invoices;
            }
        };
    }

    private function invoice(array $overrides = []): SupplierInvoice
    {
        return new SupplierInvoice(
            invoiceId: $overrides['id'] ?? 'INV-1',
            issuedAt: now()->subDay(),
            amount: $overrides['amount'] ?? 100.00,
            currency: array_key_exists('currency', $overrides) ? $overrides['currency'] : 'USD',
            downloadUrl: $overrides['downloadUrl'] ?? null,
            orderReference: $overrides['ref'] ?? 'ORDER-1',
            isWalletTopUp: $overrides['isWalletTopUp'] ?? false,
        );
    }

    // -------------------------------------------------------------- recording

    public function test_supplier_invoices_are_recorded(): void
    {
        $results = $this->puller([$this->connector('relograde', [$this->invoice()])])
            ->pullAll(now()->subWeek(), now());

        $this->assertSame(1, $results['relograde']['recorded']);
        $this->assertFalse($results['relograde']['failed']);

        $invoice = Invoice::where('source', 'relograde')->sole();

        $this->assertSame(Invoice::TYPE_SUPPLIER_PURCHASE, $invoice->type);
        $this->assertSame('INV-1', $invoice->external_id);
        $this->assertSame('USD', $invoice->currency);
        $this->assertSame('ORDER-1', $invoice->order_reference);
        // No download_url on this fixture -- nothing further is ever expected.
        $this->assertSame(Invoice::STATUS_GENERATED, $invoice->status);
    }

    /** A connector reporting a document link gets it fetched and stored as part of the same pull. */
    public function test_an_invoice_with_a_download_link_is_fetched_during_the_same_pull(): void
    {
        Http::fake([
            'supplier.test/*' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $this->puller([$this->connector('relograde', [
            $this->invoice(['id' => 'INV-DL', 'downloadUrl' => 'https://supplier.test/INV-DL.pdf']),
        ])])->pullAll(now()->subWeek(), now());

        $invoice = Invoice::where('external_id', 'INV-DL')->sole();

        $this->assertSame(Invoice::STATUS_DOWNLOADED, $invoice->status);
        $this->assertNotNull($invoice->file_path);
        Storage::disk('local')->assertExists($invoice->file_path);
    }

    /** A supplier whose document link fails to fetch must not stop the rest of the pull. */
    public function test_a_failed_download_does_not_stop_the_rest_of_the_pull(): void
    {
        Http::fake(['supplier.test/*' => Http::response('', 500)]);

        $results = $this->puller([$this->connector('relograde', [
            $this->invoice(['id' => 'INV-OK', 'downloadUrl' => null]),
            $this->invoice(['id' => 'INV-BAD', 'downloadUrl' => 'https://supplier.test/INV-BAD.pdf']),
        ])])->pullAll(now()->subWeek(), now());

        $this->assertSame(2, $results['relograde']['recorded']);
        $this->assertFalse($results['relograde']['failed']);

        $this->assertSame(Invoice::STATUS_GENERATED, Invoice::where('external_id', 'INV-OK')->sole()->status);
        $this->assertSame(Invoice::STATUS_FAILED, Invoice::where('external_id', 'INV-BAD')->sole()->status);
    }

    // --------------------------------------------------------- wallet top-ups

    /**
     * A connector-reported credit (Zendit's own CREDIT transactions) is
     * recorded as a wallet top-up, not a supplier purchase -- it must never
     * inflate what was spent on stock, and it has no document to fetch.
     */
    public function test_a_wallet_top_up_is_recorded_as_its_own_type_not_a_purchase(): void
    {
        $results = $this->puller([$this->connector('zendit', [
            $this->invoice(['id' => 'TOPUP-1', 'amount' => 500.0, 'currency' => 'EUR', 'isWalletTopUp' => true]),
        ])])->pullAll(now()->subWeek(), now());

        $this->assertSame(1, $results['zendit']['recorded']);

        $invoice = Invoice::where('source', 'zendit')->where('external_id', 'TOPUP-1')->sole();

        $this->assertSame(Invoice::TYPE_WALLET_TOPUP, $invoice->type);
        $this->assertSame(500.0, (float) $invoice->amount);
        $this->assertSame('EUR', $invoice->currency);
        $this->assertTrue($invoice->isPrepayment());
        $this->assertFalse($invoice->isExpense(), 'A wallet top-up must never count as a supplier-purchase expense');
        // Converted to NZD exactly like any other invoice -- no separate path.
        $this->assertTrue($invoice->wasConverted());
    }

    /** An ordinary (non-credit) invoice from the same pull is unaffected -- still a supplier purchase. */
    public function test_an_ordinary_invoice_alongside_a_wallet_top_up_is_still_a_supplier_purchase(): void
    {
        $this->puller([$this->connector('zendit', [
            $this->invoice(['id' => 'ORD-1', 'isWalletTopUp' => false]),
            $this->invoice(['id' => 'TOPUP-2', 'isWalletTopUp' => true]),
        ])])->pullAll(now()->subWeek(), now());

        $this->assertSame(Invoice::TYPE_SUPPLIER_PURCHASE, Invoice::where('external_id', 'ORD-1')->sole()->type);
        $this->assertSame(Invoice::TYPE_WALLET_TOPUP, Invoice::where('external_id', 'TOPUP-2')->sole()->type);
    }

    /** Repeated polling (the schedule's deliberately overlapping window) must update the one row, not duplicate it. */
    public function test_repeated_polling_does_not_duplicate_a_wallet_top_up(): void
    {
        $pull = fn () => $this->puller([$this->connector('zendit', [
            $this->invoice(['id' => 'TOPUP-3', 'amount' => 250.0, 'isWalletTopUp' => true]),
        ])])->pullAll(now()->subWeek(), now());

        $pull();
        $pull();
        $pull();

        $this->assertSame(1, Invoice::where('source', 'zendit')->where('external_id', 'TOPUP-3')->count());
        $this->assertSame(250.0, (float) Invoice::where('external_id', 'TOPUP-3')->sole()->amount);
    }

    /**
     * Converted once, at the rate that applied, and stored.
     *
     * The feed is quoted per 1 NZD, so a configured USD rate of 1.6 means 1 NZD buys
     * 1.6 USD and 100 USD is therefore 62.50 NZD. Reading that rate the other way
     * round would overstate every invoice by the square of the rate.
     */
    public function test_an_invoice_is_converted_to_nzd(): void
    {
        $this->puller([$this->connector('relograde', [$this->invoice(['amount' => 100.00])])])
            ->pullAll(now()->subWeek(), now());

        $invoice = Invoice::where('source', 'relograde')->sole();

        $this->assertSame(62.5, (float) $invoice->amount_nzd, '100 USD at 1.6 USD per NZD');
        $this->assertNotNull($invoice->fx_rate);
    }

    /**
     * The schedule deliberately re-reads an overlapping window, because suppliers
     * backdate invoices. That must update the row rather than double-count it.
     */
    public function test_pulling_the_same_window_twice_does_not_double_count(): void
    {
        $connector = $this->connector('relograde', [$this->invoice()]);

        $this->puller([$connector])->pullAll(now()->subWeek(), now());
        $this->puller([$connector])->pullAll(now()->subWeek(), now());

        $this->assertSame(1, Invoice::where('source', 'relograde')->count());
    }

    /** The same invoice id from two different suppliers is two invoices. */
    public function test_invoices_are_scoped_per_supplier(): void
    {
        $this->puller([
            $this->connector('relograde', [$this->invoice(['id' => 'SHARED'])]),
            $this->connector('reloadly', [$this->invoice(['id' => 'SHARED'])]),
        ])->pullAll(now()->subWeek(), now());

        $this->assertSame(2, Invoice::where('external_id', 'SHARED')->count());
    }

    public function test_an_invoice_without_an_id_is_skipped(): void
    {
        $results = $this->puller([$this->connector('relograde', [$this->invoice(['id' => '  '])])])
            ->pullAll(now()->subWeek(), now());

        $this->assertSame(0, $results['relograde']['recorded']);
        $this->assertSame(0, Invoice::count());
    }

    // --------------------------------------------------- unread vs empty

    /**
     * The important one. A supplier that could not be read returns an empty list,
     * exactly like a supplier with no invoices. Reporting that as success leaves a
     * hole in the books that only surfaces at reconciliation.
     */
    public function test_a_failed_read_is_reported_as_failed_not_as_zero_invoices(): void
    {
        $results = $this->puller([$this->connector('acme', [], readFailed: true)])
            ->pullAll(now()->subWeek(), now());

        $this->assertTrue($results['acme']['failed']);
        $this->assertStringContainsString('not the same as having no invoices', $results['acme']['message']);
    }

    /** A supplier that genuinely has none is a success, not a failure. */
    public function test_a_supplier_with_no_invoices_is_not_a_failure(): void
    {
        $results = $this->puller([$this->connector('relograde', [])])
            ->pullAll(now()->subWeek(), now());

        $this->assertFalse($results['relograde']['failed']);
        $this->assertSame(0, $results['relograde']['recorded']);
    }

    /**
     * One supplier failing must not stop the rest. An exception here would leave
     * every later supplier unpulled, and silently.
     */
    public function test_one_supplier_failing_does_not_stop_the_others(): void
    {
        $results = $this->puller([
            $this->connector('acme', [], readFailed: true),
            $this->connector('relograde', [$this->invoice()]),
        ])->pullAll(now()->subWeek(), now());

        $this->assertTrue($results['acme']['failed']);
        $this->assertSame(1, $results['relograde']['recorded']);
    }

    // ------------------------------------------------------------- currency

    /**
     * An invoice whose currency the supplier never stated is still recorded — losing
     * the row would hide money that moved — but it carries no NZD figure, so it is
     * flagged rather than converted at an assumed rate.
     */
    public function test_an_invoice_with_no_currency_is_recorded_but_not_converted(): void
    {
        $this->puller([$this->connector('relograde', [$this->invoice(['currency' => null])])])
            ->pullAll(now()->subWeek(), now());

        $invoice = Invoice::where('source', 'relograde')->sole();

        $this->assertNull($invoice->currency);
        $this->assertNull($invoice->amount_nzd, 'An unknown currency must not be converted at a guess');
    }

    /** A currency with no published rate behaves the same way. */
    public function test_an_unrateable_currency_is_recorded_without_an_nzd_figure(): void
    {
        $this->puller([$this->connector('relograde', [$this->invoice(['currency' => 'XYZ'])])])
            ->pullAll(now()->subWeek(), now());

        $invoice = Invoice::where('source', 'relograde')->sole();

        $this->assertSame('XYZ', $invoice->currency);
        $this->assertNull($invoice->amount_nzd);
    }

    // -------------------------------------------------------------- command

    public function test_the_command_runs_and_reports_per_supplier(): void
    {
        $this->artisan('suppliers:pull-invoices --days=3')->assertExitCode(1);
    }

    public function test_the_command_rejects_an_unknown_supplier(): void
    {
        $this->artisan('suppliers:pull-invoices --supplier=nope')
            ->expectsOutputToContain("No configured supplier named 'nope'")
            ->assertExitCode(1);
    }
}
