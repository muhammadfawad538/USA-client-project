<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\Invoicing\InvoiceRecorder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Retries a PENDING or FAILED invoice's own document, independent of
 * suppliers:pull-invoices's own 7-day lookback window -- the plan's
 * "poll and download when available" requirement, for an invoice that stays
 * unresolved longer than that window covers.
 */
class RetryInvoiceDownloadsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        config(['services.tax_fx.rates' => ['NZD' => 1.0]]);
    }

    private function recorder(): InvoiceRecorder
    {
        return app(InvoiceRecorder::class);
    }

    public function test_it_downloads_a_pending_invoices_document(): void
    {
        Http::fake(['supplier.test/*' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'RETRY-CMD-1', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/RETRY-CMD-1.pdf'
        );
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->status);

        $this->artisan('invoices:retry-downloads')->assertSuccessful();

        $this->assertSame(Invoice::STATUS_DOWNLOADED, $invoice->refresh()->status);
        $this->assertNotNull($invoice->file_path);
    }

    public function test_it_retries_a_previously_failed_invoice(): void
    {
        // A plain Http::fake() re-registration for the same exact URL does not
        // override the first response in this environment (confirmed
        // directly) -- fakeSequence() is the mechanism actually designed to
        // return different responses to successive requests against one URL.
        Http::fakeSequence('supplier.test/RETRY-CMD-2.pdf')
            ->push('', 500)
            ->push('pdf-bytes', 200, ['Content-Type' => 'application/pdf']);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'RETRY-CMD-2', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/RETRY-CMD-2.pdf'
        );
        $this->recorder()->downloadFile($invoice);
        $this->assertSame(Invoice::STATUS_FAILED, $invoice->refresh()->status);

        $this->artisan('invoices:retry-downloads')->assertSuccessful();

        $this->assertSame(Invoice::STATUS_DOWNLOADED, $invoice->refresh()->status);
    }

    /** A manual entry (GENERATED, no document to fetch) must never be touched. */
    public function test_it_leaves_generated_invoices_alone(): void
    {
        $invoice = $this->recorder()->supplierPurchase('relograde', 'RETRY-CMD-3', 10.0, 'NZD', now());
        $this->assertSame(Invoice::STATUS_GENERATED, $invoice->status);

        $this->artisan('invoices:retry-downloads')->assertSuccessful();

        $this->assertSame(Invoice::STATUS_GENERATED, $invoice->refresh()->status);
    }

    /** An already-downloaded invoice is never re-fetched. */
    public function test_it_does_not_touch_an_already_downloaded_invoice(): void
    {
        Http::fake(['supplier.test/*' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'RETRY-CMD-4', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/RETRY-CMD-4.pdf'
        );
        $this->recorder()->downloadFile($invoice);
        $filePath = $invoice->refresh()->file_path;

        Http::fake(); // any further request here would be a bug

        $this->artisan('invoices:retry-downloads')->assertSuccessful();

        $this->assertSame($filePath, $invoice->refresh()->file_path);
    }

    public function test_it_reports_success_even_when_nothing_is_pending(): void
    {
        $this->artisan('invoices:retry-downloads')->assertSuccessful();
    }

    public function test_the_limit_option_caps_how_many_are_attempted(): void
    {
        Http::fake(['supplier.test/*' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $one = $this->recorder()->supplierPurchase(
            'relograde', 'RETRY-CMD-5A', 10.0, 'NZD', now()->subDay(),
            downloadUrl: 'https://supplier.test/RETRY-CMD-5A.pdf'
        );
        $two = $this->recorder()->supplierPurchase(
            'relograde', 'RETRY-CMD-5B', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/RETRY-CMD-5B.pdf'
        );

        $this->artisan('invoices:retry-downloads', ['--limit' => 1])->assertSuccessful();

        // Ordered oldest-first, so only the earlier-issued one is attempted.
        $this->assertSame(Invoice::STATUS_DOWNLOADED, $one->refresh()->status);
        $this->assertSame(Invoice::STATUS_PENDING, $two->refresh()->status);
    }

    /**
     * One invoice throwing an unexpected exception (not one downloadFile()
     * already turns into a clean false/FAILED) must not abandon the rest of
     * the batch with no outcome recorded for them either.
     */
    public function test_an_unexpected_exception_on_one_invoice_does_not_abandon_the_rest(): void
    {
        Http::fake([
            'supplier.test/BOOM.pdf' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf']),
            'supplier.test/OK.pdf'   => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $boom = $this->recorder()->supplierPurchase(
            'relograde', 'BOOM', 10.0, 'NZD', now()->subDay(),
            downloadUrl: 'https://supplier.test/BOOM.pdf'
        );
        $ok = $this->recorder()->supplierPurchase(
            'relograde', 'OK', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/OK.pdf'
        );

        // Ordered by issued_at, so BOOM (yesterday) is attempted first: its
        // storage write throws, OK's (today) succeeds -- proving one
        // invoice's unexpected failure does not stop the other's.
        $calls = 0;
        $disk = \Mockery::mock();
        $disk->shouldReceive('put')->twice()->andReturnUsing(function () use (&$calls) {
            $calls++;

            if ($calls === 1) {
                throw new \RuntimeException('disk full');
            }

            return true;
        });
        \Illuminate\Support\Facades\Storage::shouldReceive('disk')->with('local')->twice()->andReturn($disk);

        $this->artisan('invoices:retry-downloads')->assertSuccessful();

        $this->assertSame(Invoice::STATUS_FAILED, $boom->refresh()->status);
        $this->assertSame(Invoice::STATUS_DOWNLOADED, $ok->refresh()->status);
    }

    // -------------------------------------------------------------- schedule

    public function test_it_is_scheduled_daily(): void
    {
        $schedule = app(Schedule::class);

        $events = array_values(array_filter(
            $schedule->events(),
            fn ($event) => str_contains($event->command, 'invoices:retry-downloads')
        ));

        $this->assertCount(1, $events, 'invoices:retry-downloads must be scheduled exactly once.');
        $this->assertSame('40 4 * * *', $events[0]->expression);
    }
}
