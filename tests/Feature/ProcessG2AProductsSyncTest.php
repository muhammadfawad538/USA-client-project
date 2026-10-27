<?php

namespace Tests\Feature;

use App\Jobs\ProcessG2AProductsSync;
use App\Models\G2AProduct;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\Marketplaces\Connectors\G2AMarketplace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Caching G2A's own seller-facing product catalogue (GET /v1/products)
 * locally -- the G2A equivalent of ProcessG2GProductsSync. G2A's endpoint
 * has no brand/category scoping (confirmed: no service_id/brand_id
 * parameter exists for it), so unlike its G2G counterpart this is one
 * single job walking the whole catalogue page by page, not one dispatched
 * per brand.
 *
 * No automatic matching is exercised or implied here -- these tests only
 * cover the cache itself: pagination, filters, and upsert behaviour.
 */
class ProcessG2AProductsSyncTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://sandboxapi.g2a.com';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'services.g2a.api_hash'   => 'test-hash',
            'services.g2a.api_secret' => 'test-secret',
            'services.g2a.base_url'  => self::HOST,
        ]);
    }

    private function fakeToken(): array
    {
        return [self::HOST.'/oauth/token' => Http::response(['access_token' => 'tok-1', 'expires_in' => 300])];
    }

    private function doc(string $id, string $name, array $overrides = []): array
    {
        return array_merge([
            'id'         => $id,
            'name'       => $name,
            'qty'        => 10,
            'region'     => 'GLOBAL',
            'platform'   => 'Steam',
            'publisher'  => 'Example Publisher',
            'categories' => [['id' => 189, 'name' => 'Games']],
        ], $overrides);
    }

    // ----------------------------------------------------------------- pagination

    public function test_it_walks_every_page_until_a_short_page_ends_it(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::sequence()
                ->push(['total' => 3, 'page' => 1, 'docs' => [
                    $this->doc('10000000000001', 'Game One'),
                    $this->doc('10000000000002', 'Game Two'),
                ]])
                ->push(['total' => 3, 'page' => 2, 'docs' => [
                    $this->doc('10000000000003', 'Game Three'),
                ]])
                ->push(['total' => 3, 'page' => 3, 'docs' => []]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $this->assertSame(3, G2AProduct::count());
        $this->assertDatabaseHas('g2a_products', ['product_id' => '10000000000001', 'name' => 'Game One']);
        $this->assertDatabaseHas('g2a_products', ['product_id' => '10000000000003', 'name' => 'Game Three']);
    }

    public function test_the_resume_cursor_is_cleared_once_the_walk_finishes_naturally(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 0, 'page' => 1, 'docs' => []]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $this->assertNull(Cache::get('g2a-products-sync-page'));
    }

    // ----------------------------------------------------------------- upsert behaviour

    public function test_running_the_sync_twice_does_not_duplicate_products(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 1, 'page' => 1, 'docs' => [
                $this->doc('10000000000001', 'Game One'),
            ]]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());
        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $this->assertSame(1, G2AProduct::where('product_id', '10000000000001')->count());
    }

    public function test_an_existing_product_is_refreshed_not_left_stale(): void
    {
        G2AProduct::create([
            'product_id' => '10000000000001',
            'name'       => 'Old Name',
            'qty'        => 1,
        ]);

        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 1, 'page' => 1, 'docs' => [
                $this->doc('10000000000001', 'New Name', ['qty' => 50]),
            ]]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $product = G2AProduct::where('product_id', '10000000000001')->first();
        $this->assertSame('New Name', $product->name);
        $this->assertSame(50, $product->qty);
    }

    /** All confirmed catalogue fields are stored, including the nested categories array. */
    public function test_it_stores_every_confirmed_field(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 1, 'page' => 1, 'docs' => [
                $this->doc('10000000000001', 'Game One', [
                    'region'     => 'EU',
                    'platform'   => 'Xbox',
                    'publisher'  => 'Acme Games',
                    'qty'        => 42,
                    'categories' => [['id' => 5, 'name' => 'Software']],
                ]),
            ]]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $product = G2AProduct::where('product_id', '10000000000001')->first();
        $this->assertSame('Game One', $product->name);
        $this->assertSame('EU', $product->region);
        $this->assertSame('Xbox', $product->platform);
        $this->assertSame('Acme Games', $product->publisher);
        $this->assertSame(42, $product->qty);
        $this->assertSame([['id' => 5, 'name' => 'Software']], $product->categories);
    }

    public function test_a_row_with_no_product_id_is_skipped_rather_than_erroring(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 1, 'page' => 1, 'docs' => [
                ['name' => 'No id here'],
                $this->doc('10000000000001', 'Game One'),
            ]]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $this->assertSame(1, G2AProduct::count());
    }

    // ----------------------------------------------------------------- filters

    public function test_includeoutofstock_is_always_sent_true(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 0, 'page' => 1, 'docs' => []]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        Http::assertSent(fn ($request) => str_starts_with($request->url(), self::HOST.'/v1/products')
            && $request['includeOutOfStock'] === true);
    }

    /** updatedAtFrom/updatedAtTo are passed through only when actually given -- a full walk sends neither. */
    public function test_a_full_walk_sends_no_updated_at_filters(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 0, 'page' => 1, 'docs' => []]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        Http::assertSent(fn ($request) => str_starts_with($request->url(), self::HOST.'/v1/products')
            && ! isset($request['updatedAtFrom']) && ! isset($request['updatedAtTo']));
    }

    public function test_an_incremental_walk_sends_the_given_updated_at_window(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 0, 'page' => 1, 'docs' => []]),
        ]);

        (new ProcessG2AProductsSync('2026-10-01', '2026-10-07'))->handle(new G2AMarketplace());

        Http::assertSent(fn ($request) => str_starts_with($request->url(), self::HOST.'/v1/products')
            && $request['updatedAtFrom'] === '2026-10-01' && $request['updatedAtTo'] === '2026-10-07');
    }

    // ----------------------------------------------------------------- safety

    /** A malformed/failed response must stop the walk cleanly, never throw, and never wipe the existing cache. */
    public function test_a_malformed_response_stops_the_walk_without_erroring(): void
    {
        G2AProduct::create(['product_id' => 'pre-existing', 'name' => 'Already Cached']);

        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response([], 500),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $this->assertDatabaseHas('g2a_products', ['product_id' => 'pre-existing']);
    }

    public function test_a_throttle_releases_the_job_rather_than_failing_it(): void
    {
        $g2a = $this->mock(G2AMarketplace::class, function ($mock) {
            $mock->shouldReceive('products')->once()->andThrow(new ApiRateLimitException('g2a', 17));
        });

        $job = (new ProcessG2AProductsSync())->withFakeQueueInteractions();
        $job->handle($g2a);

        $job->assertReleased(17);
        $job->assertNotFailed();
    }

    public function test_retry_until_gives_the_job_two_hours_to_survive_throttling(): void
    {
        $job = new ProcessG2AProductsSync();

        $this->assertEqualsWithDelta(
            now()->addHours(2)->getTimestamp(),
            $job->retryUntil()->getTimestamp(),
            5
        );
    }

    // ------------------------------------------------------------ sync_logs

    /**
     * The client's own report: triggering a G2A sync showed nothing on the
     * Sync Logs screen at all -- confirmed true, this job wrote only to the
     * server's own log file (Log::info/Log::error), never to sync_logs.
     */
    public function test_a_successful_walk_is_recorded_in_sync_logs(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::sequence()
                ->push(['total' => 2, 'page' => 1, 'docs' => [
                    $this->doc('10000000000001', 'Game One'),
                    $this->doc('10000000000002', 'Game Two'),
                ]])
                ->push(['total' => 2, 'page' => 2, 'docs' => []]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $log = \App\Models\SyncLog::where('provider', 'g2a')->where('type', 'catalog_sync')->first();

        $this->assertNotNull($log, 'A sync_logs row must exist after a G2A catalogue walk');
        $this->assertSame('success', $log->status);
        $this->assertSame(2, $log->total_count);
        $this->assertNotNull($log->completed_at);
    }

    /** A malformed response is recorded as a real failure, not silence. */
    public function test_a_malformed_response_is_recorded_as_failed(): void
    {
        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['unexpected' => 'shape'], 200),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $log = \App\Models\SyncLog::where('provider', 'g2a')->where('type', 'catalog_sync')->first();

        $this->assertNotNull($log);
        $this->assertSame('failed', $log->status);
        $this->assertNotNull($log->completed_at);
    }

    /**
     * A throttle-and-resume must update the one row already showing
     * "running", not leave it stranded while a second row appears -- the
     * log id is carried in cache the same way the page cursor already is.
     */
    public function test_a_throttled_run_keeps_the_log_running_and_a_resume_reuses_the_same_row(): void
    {
        $g2a = $this->mock(G2AMarketplace::class, function ($mock) {
            $mock->shouldReceive('products')->once()->andThrow(new ApiRateLimitException('g2a', 5));
        });

        $job = (new ProcessG2AProductsSync())->withFakeQueueInteractions();
        $job->handle($g2a);

        $this->assertSame(1, \App\Models\SyncLog::where('provider', 'g2a')->where('type', 'catalog_sync')->count());
        $log = \App\Models\SyncLog::where('provider', 'g2a')->where('type', 'catalog_sync')->first();
        $this->assertSame('running', $log->status);

        // Simulate the resumed dispatch: same cached page cursor is still
        // live (the job under test never advanced it), so the resume should
        // find and reuse the same log row rather than create a second one.
        Cache::put('g2a-products-sync-page', 1, now()->addHour());

        Http::fake($this->fakeToken() + [
            self::HOST.'/v1/products*' => Http::response(['total' => 0, 'page' => 1, 'docs' => []]),
        ]);

        (new ProcessG2AProductsSync())->handle(new G2AMarketplace());

        $this->assertSame(1, \App\Models\SyncLog::where('provider', 'g2a')->where('type', 'catalog_sync')->count());
        $this->assertSame('success', $log->fresh()->status);
    }
}
