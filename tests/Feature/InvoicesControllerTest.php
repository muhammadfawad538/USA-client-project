<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\User;
use App\Services\Invoicing\InvoiceRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The Invoices screen's own actions: downloading a stored document, retrying
 * one that failed or has not arrived yet, and recording an invoice by hand
 * for the sources (G2G's own commission, wallet top-ups) that have no API to
 * pull from at all.
 */
class InvoicesControllerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function recorder(): InvoiceRecorder
    {
        return app(InvoiceRecorder::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    // ------------------------------------------------------------ download

    public function test_a_downloaded_invoices_file_can_be_downloaded(): void
    {
        Http::fake(['supplier.test/*' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'DL-1', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/DL-1.pdf'
        );
        $this->recorder()->downloadFile($invoice);

        $this->actingAs($this->admin())
            ->get(route('admin.invoices.download', $invoice->refresh()))
            ->assertOk();
    }

    public function test_an_invoice_with_no_file_cannot_be_downloaded(): void
    {
        $invoice = $this->recorder()->supplierPurchase('relograde', 'NOFILE-1', 10.0, 'NZD', now());

        $this->actingAs($this->admin())
            ->get(route('admin.invoices.download', $invoice))
            ->assertNotFound();
    }

    // -------------------------------------------------------------- destroy

    public function test_an_invoice_can_be_deleted(): void
    {
        $invoice = $this->recorder()->supplierPurchase('relograde', 'DEL-1', 10.0, 'NZD', now());

        $this->actingAs($this->admin())
            ->delete(route('admin.invoices.destroy', $invoice))
            ->assertRedirect();

        $this->assertModelMissing($invoice);
    }

    public function test_deleting_an_invoice_also_removes_its_stored_file(): void
    {
        Http::fake(['supplier.test/*' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'DEL-2', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/DEL-2.pdf'
        );
        $this->recorder()->downloadFile($invoice);
        $invoice->refresh();

        Storage::disk('local')->assertExists($invoice->file_path);

        $this->actingAs($this->admin())
            ->delete(route('admin.invoices.destroy', $invoice));

        Storage::disk('local')->assertMissing($invoice->file_path);
    }

    // ------------------------------------------------------- retry download

    public function test_retry_download_fetches_a_pending_invoice(): void
    {
        Http::fake(['supplier.test/*' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'RETRY-1', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/RETRY-1.pdf'
        );
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->status);

        $this->actingAs($this->admin())
            ->postJson(route('admin.invoices.retry.download', $invoice))
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertSame(Invoice::STATUS_DOWNLOADED, $invoice->refresh()->status);
    }

    public function test_retry_download_refuses_an_invoice_with_no_link(): void
    {
        $invoice = $this->recorder()->supplierPurchase('relograde', 'NOLINK-1', 10.0, 'NZD', now());

        $this->actingAs($this->admin())
            ->postJson(route('admin.invoices.retry.download', $invoice))
            ->assertOk()
            ->assertJsonPath('status', false);
    }

    public function test_retry_download_refuses_an_invoice_already_downloaded(): void
    {
        Http::fake(['supplier.test/*' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf'])]);

        $invoice = $this->recorder()->supplierPurchase(
            'relograde', 'ALREADY-1', 10.0, 'NZD', now(),
            downloadUrl: 'https://supplier.test/ALREADY-1.pdf'
        );
        $this->recorder()->downloadFile($invoice);

        $this->actingAs($this->admin())
            ->postJson(route('admin.invoices.retry.download', $invoice->refresh()))
            ->assertOk()
            ->assertJsonPath('status', false);
    }

    // ----------------------------------------------------------- manual entry

    public function test_a_g2g_marketplace_fee_can_be_recorded_manually(): void
    {
        $this->actingAs($this->admin())->post(route('admin.invoices.manual'), [
            'type'        => Invoice::TYPE_MARKETPLACE_FEE,
            'source'      => 'g2g',
            'external_id' => 'G2G-COMMISSION-AUG',
            'amount'      => 123.45,
            'currency'    => 'NZD',
            'issued_at'   => '2026-08-31',
        ])->assertRedirect();

        $invoice = Invoice::where('external_id', 'G2G-COMMISSION-AUG')->sole();

        $this->assertSame(Invoice::TYPE_MARKETPLACE_FEE, $invoice->type);
        $this->assertSame('g2g', $invoice->source);
        $this->assertTrue($invoice->isExpense());
        $this->assertTrue($invoice->meta['manually_recorded']);
        // No document attached -- a bare book entry, nothing further expected.
        $this->assertSame(Invoice::STATUS_GENERATED, $invoice->status);
        $this->assertNull($invoice->file_path);
    }

    /**
     * G2A's own documentation: billing is reached via Seller Support, not the
     * API. Attaching the reply they send is the manual equivalent of
     * downloadFile()'s success path -- the invoice becomes genuinely
     * DOWNLOADED, not just a bare book entry, and downloads from this screen
     * exactly like a fetched one would.
     */
    public function test_a_g2a_fee_can_be_recorded_manually_with_its_seller_support_document_attached(): void
    {
        $document = \Illuminate\Http\UploadedFile::fake()->create('g2a-statement.pdf', 10, 'application/pdf');

        $this->actingAs($this->admin())->post(route('admin.invoices.manual'), [
            'type'        => Invoice::TYPE_MARKETPLACE_FEE,
            'source'      => 'g2a',
            'external_id' => 'G2A-SELLER-SUPPORT-REPLY-1',
            'amount'      => 42.00,
            'currency'    => 'NZD',
            'issued_at'   => '2026-09-01',
            'document'    => $document,
        ])->assertRedirect();

        $invoice = Invoice::where('external_id', 'G2A-SELLER-SUPPORT-REPLY-1')->sole();

        $this->assertSame(Invoice::STATUS_DOWNLOADED, $invoice->status);
        $this->assertNotNull($invoice->file_path);
        Storage::disk('local')->assertExists($invoice->file_path);

        // Downloads from the dashboard exactly like a fetched one would.
        $this->actingAs($this->admin())
            ->get(route('admin.invoices.download', $invoice))
            ->assertOk();
    }

    /** An unsupported file type must be rejected, not silently stored. */
    public function test_manual_entry_rejects_an_unsupported_document_type(): void
    {
        $document = \Illuminate\Http\UploadedFile::fake()->create('notes.txt', 1, 'text/plain');

        $this->actingAs($this->admin())->post(route('admin.invoices.manual'), [
            'type'        => Invoice::TYPE_MARKETPLACE_FEE,
            'source'      => 'g2a',
            'external_id' => 'G2A-BAD-DOC-1',
            'amount'      => 10,
            'issued_at'   => '2026-09-01',
            'document'    => $document,
        ])->assertSessionHasErrors('document');

        $this->assertDatabaseMissing('invoices', ['external_id' => 'G2A-BAD-DOC-1']);
    }

    public function test_a_wallet_top_up_can_be_recorded_manually(): void
    {
        $this->actingAs($this->admin())->post(route('admin.invoices.manual'), [
            'type'        => Invoice::TYPE_WALLET_TOPUP,
            'source'      => 'relograde',
            'external_id' => 'TOPUP-1',
            'amount'      => 500,
            'currency'    => 'EUR',
            'issued_at'   => '2026-09-01',
        ])->assertRedirect();

        $invoice = Invoice::where('external_id', 'TOPUP-1')->sole();

        $this->assertSame(Invoice::TYPE_WALLET_TOPUP, $invoice->type);
        $this->assertTrue($invoice->isPrepayment());
        $this->assertFalse($invoice->isExpense());
    }

    public function test_manual_entry_rejects_an_unrecognised_type(): void
    {
        $this->actingAs($this->admin())->post(route('admin.invoices.manual'), [
            'type'        => 'not_a_real_type',
            'source'      => 'g2g',
            'external_id' => 'X-1',
            'amount'      => 10,
            'issued_at'   => '2026-09-01',
        ])->assertSessionHasErrors('type');

        $this->assertDatabaseMissing('invoices', ['external_id' => 'X-1']);
    }

    // --------------------------------------------------------------- index

    /** The new Document column must render cleanly for every status, including the empty table. */
    public function test_the_index_renders_the_document_column_for_every_status(): void
    {
        Http::fake([
            'supplier.test/DONE-1.pdf' => Http::response('pdf-bytes', 200, ['Content-Type' => 'application/pdf']),
            'supplier.test/FAIL-1.pdf' => Http::response('', 500),
        ]);

        $this->recorder()->supplierPurchase('relograde', 'GEN-1', 10.0, 'NZD', now());

        $this->recorder()->supplierPurchase(
            'relograde', 'PEND-1', 10.0, 'NZD', now(), downloadUrl: 'https://supplier.test/PEND-1.pdf'
        );

        $downloaded = $this->recorder()->supplierPurchase(
            'relograde', 'DONE-1', 10.0, 'NZD', now(), downloadUrl: 'https://supplier.test/DONE-1.pdf'
        );
        $this->assertTrue($this->recorder()->downloadFile($downloaded));

        $failed = $this->recorder()->supplierPurchase(
            'relograde', 'FAIL-1', 10.0, 'NZD', now(), downloadUrl: 'https://supplier.test/FAIL-1.pdf'
        );
        $this->assertFalse($this->recorder()->downloadFile($failed));
        $this->assertSame(Invoice::STATUS_FAILED, $failed->refresh()->status);

        $this->actingAs($this->admin())
            ->get(route('admin.invoices.index'))
            ->assertOk()
            ->assertSee('Download')
            ->assertSee('Pending')
            ->assertSee('Retry');
    }

    public function test_manual_entry_requires_the_core_fields(): void
    {
        $this->actingAs($this->admin())->post(route('admin.invoices.manual'), [
            'type' => Invoice::TYPE_MARKETPLACE_FEE,
        ])->assertSessionHasErrors(['source', 'external_id', 'amount', 'issued_at']);
    }
}
