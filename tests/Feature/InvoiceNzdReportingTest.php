<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\Invoicing\InvoiceRecorder;
use App\Services\Invoicing\TaxFxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Invoices in NZD for New Zealand tax reporting — the client's 6 Aug requirement.
 *
 * The point of most of these is auditability: a tax figure has to be traceable back
 * to a published rate, from a named source, on a stated date.
 */
class InvoiceNzdReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');

        // Pinned rates, quoted per 1 NZD, so the tests do not depend on a feed.
        config([
            'services.tax_fx.source_name' => 'RBNZ',
            'services.tax_fx.rates' => [
                'AUD' => 0.92,
                'EUR' => 0.55,
                'USD' => 0.60,
            ],
        ]);
    }

    private function recorder(): InvoiceRecorder
    {
        return app(InvoiceRecorder::class);
    }

    // ------------------------------------------------------- conversion

    public function test_a_foreign_amount_is_converted_to_nzd(): void
    {
        // 0.55 AUD... rather: 0.55 EUR per NZD, so 55 EUR is 100 NZD.
        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'INV-1', 55.00, 'EUR', Carbon::parse('2026-08-07')
        );

        $this->assertSame(100.0, $invoice->amount_nzd);
        $this->assertSame(55.0, $invoice->amount, 'The original amount is preserved');
        $this->assertSame('EUR', $invoice->currency);
    }

    /** The client asked specifically for AUD to NZD to be shown. */
    public function test_aud_converts_and_reads_clearly(): void
    {
        $invoice = $this->recorder()->consumerSale(
            'g2g', 'ORD-1', 92.00, 'AUD', Carbon::parse('2026-08-07')
        );

        $this->assertSame(100.0, $invoice->amount_nzd);
        $this->assertStringContainsString('92.00 AUD to 100.00 NZD', $invoice->conversionNote());
    }

    public function test_an_nzd_invoice_needs_no_conversion(): void
    {
        $invoice = $this->recorder()->walletTopUp(
            'relograde', 'TOP-1', 500.00, 'NZD', Carbon::parse('2026-08-07')
        );

        $this->assertSame(500.0, $invoice->amount_nzd);
        $this->assertSame(1.0, $invoice->fx_rate);
    }

    // -------------------------------------------------------- audit trail

    /**
     * The compliance requirement: the figure, the rate, the source and the date it
     * was published all have to sit on the invoice.
     */
    public function test_every_conversion_records_its_source_and_date(): void
    {
        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'INV-2', 55.00, 'EUR', Carbon::parse('2026-08-07')
        );

        $this->assertNotNull($invoice->fx_rate);
        $this->assertNotNull($invoice->fx_rate_at);
        $this->assertStringContainsString('RBNZ', $invoice->fx_source);
    }

    public function test_the_conversion_note_shows_the_working(): void
    {
        $note = $this->recorder()
            ->supplierPurchase('relograde', 'INV-3', 55.00, 'EUR', Carbon::parse('2026-08-07'))
            ->conversionNote();

        $this->assertStringContainsString('55.00 EUR', $note);
        $this->assertStringContainsString('100.00 NZD', $note);
        $this->assertStringContainsString('RBNZ', $note);
    }

    public function test_the_source_is_configurable_for_an_approved_provider(): void
    {
        config(['services.tax_fx.source_name' => 'XE']);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'INV-4', 55.00, 'EUR', Carbon::parse('2026-08-07')
        );

        $this->assertStringContainsString('XE', $invoice->fx_source);
    }

    /**
     * A missing rate leaves a gap rather than a fabricated number. An invented
     * figure in a tax return is worse than an acknowledged blank.
     */
    public function test_an_unknown_currency_is_left_unconverted(): void
    {
        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'INV-5', 1000.00, 'HUF', Carbon::parse('2026-08-07')
        );

        $this->assertNull($invoice->amount_nzd);
        $this->assertFalse($invoice->wasConverted());
        $this->assertStringContainsString('no published rate', $invoice->conversionNote());
        $this->assertSame(1000.0, $invoice->amount, 'The original is still recorded');
    }

    public function test_unconverted_invoices_are_findable(): void
    {
        $this->recorder()->supplierPurchase('relograde', 'A', 10.0, 'EUR', Carbon::parse('2026-08-07'));
        $this->recorder()->supplierPurchase('relograde', 'B', 10.0, 'HUF', Carbon::parse('2026-08-07'));

        $this->assertSame(1, Invoice::missingConversion()->count());
    }

    public function test_gaps_can_be_backfilled_once_a_rate_exists(): void
    {
        $this->recorder()->supplierPurchase('relograde', 'C', 100.0, 'HUF', Carbon::parse('2026-08-07'));
        $this->assertSame(1, Invoice::missingConversion()->count());

        config(['services.tax_fx.rates' => ['HUF' => 200.0]]);
        app(TaxFxService::class)->forget();

        $this->assertSame(1, $this->recorder()->backfillMissingConversions());
        $this->assertSame(0, Invoice::missingConversion()->count());
    }

    // ------------------------------------------------------- invoice types

    public function test_all_three_invoice_types_are_recorded(): void
    {
        $at = Carbon::parse('2026-08-07');

        $this->recorder()->supplierPurchase('relograde', 'P-1', 55.0, 'EUR', $at);
        $this->recorder()->walletTopUp('relograde', 'T-1', 500.0, 'NZD', $at);
        $this->recorder()->consumerSale('g2g', 'S-1', 92.0, 'AUD', $at);

        $this->assertSame(1, Invoice::ofType(Invoice::TYPE_SUPPLIER_PURCHASE)->count());
        $this->assertSame(1, Invoice::ofType(Invoice::TYPE_WALLET_TOPUP)->count());
        $this->assertSame(1, Invoice::ofType(Invoice::TYPE_CONSUMER)->count());
    }

    /** Money out versus money in, which is what a tax report needs to separate. */
    public function test_expenses_are_distinguished_from_sales(): void
    {
        $at = Carbon::parse('2026-08-07');

        $this->assertTrue($this->recorder()->supplierPurchase('relograde', 'P-2', 1.0, 'NZD', $at)->isExpense());
        $this->assertTrue($this->recorder()->marketplaceFee('g2g', 'F-2', 1.0, 'NZD', $at)->isExpense());
        $this->assertFalse($this->recorder()->consumerSale('g2g', 'S-2', 1.0, 'NZD', $at)->isExpense());
    }

    /**
     * A wallet top-up is a prepayment, not a cost.
     *
     * The client's point on 24 Aug, and it is right: moving your own money into a
     * supplier's wallet buys nothing. The cost lands when stock is purchased with it,
     * and counting both would claim the same money twice on a tax return.
     */
    public function test_a_wallet_top_up_is_not_a_deductible_expense(): void
    {
        $topUp = $this->recorder()->walletTopUp('relograde', 'T-2', 500.0, 'NZD', Carbon::parse('2026-08-07'));

        $this->assertFalse($topUp->isExpense(), 'A top-up must not be counted as a cost');
        $this->assertTrue($topUp->isPrepayment());
    }

    /** It is still recorded, because it is how a wallet balance is reconciled. */
    public function test_a_wallet_top_up_is_still_recorded(): void
    {
        $this->recorder()->walletTopUp('relograde', 'T-3', 500.0, 'NZD', Carbon::parse('2026-08-07'));

        $this->assertSame(1, Invoice::ofType(Invoice::TYPE_WALLET_TOPUP)->count());
    }

    /**
     * Marketplace commission is a deductible cost, so it has to be captured.
     *
     * G2G emails sellers a monthly tax invoice for its commission and G2A deducts a
     * per-sale fee. A report that counts gross sales without them overstates income.
     */
    public function test_marketplace_commission_is_recorded_as_an_expense(): void
    {
        $invoice = $this->recorder()->marketplaceFee(
            'g2g', 'G2G-FEE-2026-08', 92.00, 'AUD', Carbon::parse('2026-08-31')
        );

        $this->assertSame(Invoice::TYPE_MARKETPLACE_FEE, $invoice->type);
        $this->assertTrue($invoice->isExpense());
        $this->assertSame(100.0, $invoice->amount_nzd);
    }

    /**
     * The plan notes some invoices arrive days after the order, so the same one gets
     * polled repeatedly. That must refresh the record, not duplicate it.
     */
    public function test_re_polling_an_invoice_updates_rather_than_duplicates(): void
    {
        $at = Carbon::parse('2026-08-07');

        $this->recorder()->supplierPurchase('relograde', 'SAME-ID', 50.0, 'NZD', $at);
        $this->recorder()->supplierPurchase('relograde', 'SAME-ID', 75.0, 'NZD', $at);

        $this->assertSame(1, Invoice::count());
        $this->assertSame(75.0, Invoice::first()->amount);
    }

    /** Two suppliers may use the same reference without colliding. */
    public function test_the_same_reference_from_different_sources_is_kept_apart(): void
    {
        $at = Carbon::parse('2026-08-07');

        $this->recorder()->supplierPurchase('relograde', 'INV-100', 10.0, 'NZD', $at);
        $this->recorder()->supplierPurchase('reloadly', 'INV-100', 20.0, 'NZD', $at);

        $this->assertSame(2, Invoice::count());
    }

    public function test_invoices_can_be_filtered_by_date_range(): void
    {
        $this->recorder()->supplierPurchase('relograde', 'JUL', 10.0, 'NZD', Carbon::parse('2026-07-15'));
        $this->recorder()->supplierPurchase('relograde', 'AUG', 10.0, 'NZD', Carbon::parse('2026-08-15'));

        $this->assertSame(1, Invoice::between('2026-08-01', '2026-08-31')->count());
    }

    // --------------------------------------------- separation from pricing

    /**
     * Pricing adds a fee buffer to be conservative about margin. Tax reporting must
     * not: a buffer in a tax return would misstate it.
     */
    public function test_the_pricing_buffer_is_not_applied_to_tax_figures(): void
    {
        config(['services.currency.buffer_percent' => 10]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'INV-6', 55.00, 'EUR', Carbon::parse('2026-08-07')
        );

        $this->assertSame(100.0, $invoice->amount_nzd, 'Exactly the published rate, with no buffer');
    }

    /**
     * An invoice must not claim a source the rate did not come from.
     *
     * The source name defaulted to "RBNZ" while the rates were fetched from a free
     * public API, so every invoice recorded a provenance that was untrue. On a
     * figure destined for a tax return that is worse than recording nothing,
     * because it looks authoritative and nobody thinks to check it.
     */
    public function test_the_recorded_fx_source_is_the_feed_actually_used(): void
    {
        config([
            'services.tax_fx.source_name' => null,
            'services.tax_fx.rates_url'   => 'https://open.er-api.com/v6/latest/NZD',
        ]);

        $this->assertSame('open.er-api.com', app(TaxFxService::class)->sourceName());
    }

    /** An explicit name is honoured, for when the feed genuinely is that source. */
    public function test_an_explicit_source_name_is_used_when_set(): void
    {
        config(['services.tax_fx.source_name' => 'RBNZ']);

        $this->assertSame('RBNZ', app(TaxFxService::class)->sourceName());
    }

    /** With no feed and no name it says so rather than inventing an authority. */
    public function test_an_unknown_source_is_named_as_unknown(): void
    {
        config(['services.tax_fx.source_name' => null, 'services.tax_fx.rates_url' => '']);

        $this->assertSame('unknown source', app(TaxFxService::class)->sourceName());
    }

    // ----------------------------------------------- recording vs. a document

    /** No download_url at all means this row IS the record -- nothing further is ever expected. */
    public function test_an_invoice_recorded_with_no_download_url_is_generated_not_pending(): void
    {
        $invoice = $this->recorder()->supplierPurchase('relograde', 'NO-URL-1', 10.0, 'NZD', Carbon::now());

        $this->assertSame(Invoice::STATUS_GENERATED, $invoice->status);
        $this->assertNull($invoice->download_url);
        $this->assertNull($invoice->file_path);
    }

    /** A download_url means a real document exists elsewhere, not yet fetched. */
    public function test_an_invoice_recorded_with_a_download_url_starts_pending(): void
    {
        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'URL-1', 10.0, 'NZD', Carbon::now(),
            downloadUrl: 'https://supplier.test/invoices/URL-1.pdf'
        );

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->status);
        $this->assertSame('https://supplier.test/invoices/URL-1.pdf', $invoice->download_url);
    }

    public function test_download_file_stores_the_document_and_marks_it_downloaded(): void
    {
        Http::fake([
            'supplier.test/*' => Http::response('%PDF-1.4 fake body', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'URL-2', 10.0, 'NZD', Carbon::now(),
            downloadUrl: 'https://supplier.test/invoices/URL-2.pdf'
        );

        $result = $this->recorder()->downloadFile($invoice);

        $this->assertTrue($result);
        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_DOWNLOADED, $invoice->status);
        $this->assertNotNull($invoice->file_path);
        Storage::disk('local')->assertExists($invoice->file_path);
        $this->assertSame('%PDF-1.4 fake body', Storage::disk('local')->get($invoice->file_path));
    }

    public function test_download_file_marks_a_failed_fetch_as_failed_not_pending_forever(): void
    {
        Http::fake(['supplier.test/*' => Http::response('', 500)]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'URL-3', 10.0, 'NZD', Carbon::now(),
            downloadUrl: 'https://supplier.test/invoices/URL-3.pdf'
        );

        $result = $this->recorder()->downloadFile($invoice);

        $this->assertFalse($result);
        $this->assertSame(Invoice::STATUS_FAILED, $invoice->refresh()->status);
        $this->assertNull($invoice->file_path);
    }

    /** No URL at all: nothing to fetch, so this is a no-op rather than a failure. */
    public function test_download_file_is_a_no_op_without_a_url(): void
    {
        $invoice = $this->recorder()->supplierPurchase('relograde', 'NO-URL-2', 10.0, 'NZD', Carbon::now());

        $this->assertFalse($this->recorder()->downloadFile($invoice));
        $this->assertSame(Invoice::STATUS_GENERATED, $invoice->refresh()->status);
    }

    /** Already downloaded: must never re-fetch and overwrite a file already held. */
    public function test_download_file_does_not_refetch_an_already_downloaded_invoice(): void
    {
        Http::fake(['supplier.test/*' => Http::response('body', 200, ['Content-Type' => 'application/pdf'])]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'URL-4', 10.0, 'NZD', Carbon::now(),
            downloadUrl: 'https://supplier.test/invoices/URL-4.pdf'
        );
        $this->recorder()->downloadFile($invoice);

        Http::fake(); // any further call here would be a bug, not re-fetching

        $this->assertFalse($this->recorder()->downloadFile($invoice->refresh()));
    }

    /**
     * The exact reported regression: an invoice successfully downloaded on
     * one pull, then re-pulled on a later run inside the schedule's
     * deliberately overlapping window, must not have its status knocked back
     * to PENDING -- the Document column would otherwise show "Pending"
     * forever and hide a working Download link, even though the file is
     * still there.
     */
    public function test_re_pulling_an_already_downloaded_invoice_preserves_its_status(): void
    {
        Http::fake(['supplier.test/REPOLL-1.pdf' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'REPOLL-1', 10.0, 'NZD', Carbon::now(),
            downloadUrl: 'https://supplier.test/REPOLL-1.pdf'
        );
        $this->recorder()->downloadFile($invoice);

        $this->assertSame(Invoice::STATUS_DOWNLOADED, $invoice->refresh()->status);
        $filePath = $invoice->file_path;
        $this->assertNotNull($filePath);

        // Simulates the next scheduled pull re-recording the same invoice --
        // same source/external_id, same download_url, nothing re-fetched.
        $rePulled = $this->recorder()->supplierPurchase(
            'relograde', 'REPOLL-1', 10.0, 'NZD', Carbon::now(),
            downloadUrl: 'https://supplier.test/REPOLL-1.pdf'
        );

        $this->assertSame(Invoice::STATUS_DOWNLOADED, $rePulled->status, 'Re-polling must not regress an already-downloaded invoice to pending');
        $this->assertSame($filePath, $rePulled->file_path);
        $this->assertSame($invoice->id, $rePulled->id);
    }

    /**
     * A fetch that succeeds but a storage write that fails is a different
     * failure from "the supplier's link didn't work" (downloadFile()'s own
     * other branch), but must land the invoice on FAILED just the same --
     * not crash uncaught, abandoning it with no status update at all.
     */
    public function test_download_file_marks_failed_when_the_local_storage_write_fails(): void
    {
        Http::fake(['supplier.test/STORAGE-FAIL.pdf' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->once()->andThrow(new \RuntimeException('disk full'));
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'STORAGE-FAIL', 10.0, 'NZD', Carbon::now(),
            downloadUrl: 'https://supplier.test/STORAGE-FAIL.pdf'
        );

        $this->assertFalse($this->recorder()->downloadFile($invoice));
        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_FAILED, $invoice->status);
        $this->assertNull($invoice->file_path);
    }
}
