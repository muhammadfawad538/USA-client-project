<?php

namespace Tests\Feature;

use App\Jobs\SyncSupplierCatalogJob;
use Illuminate\Support\Facades\Queue;
use App\Models\AdminAlert;
use App\Models\SupplierProductOffer;
use App\Models\SyncLog;
use App\Models\Product;
use App\Services\CurrencyConverter;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Data\SupplierProductData;
use App\Services\Suppliers\Exceptions\SupplierRateLimitException;
use App\Services\Suppliers\SupplierRegistry;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Continuous catalog sync — plan Phase 2a Step 6.
 */
class SupplierCatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $o = []): SupplierProductData
    {
        return new SupplierProductData(
            supplierSku: $o['sku'] ?? 'sku-1',
            name: $o['name'] ?? 'Amazon 50 GBP UK',
            costPrice: $o['cost'] ?? 40.0,
            // array_key_exists, not ??, so a test can say "this supplier stated no
            // currency" rather than that phrase silently meaning USD.
            currency: array_key_exists('currency', $o) ? $o['currency'] : 'USD',
            inStock: $o['inStock'] ?? true,
            productType: 'Gift Card',
            region: $o['region'] ?? 'GB',
            platform: null,
            brand: $o['brand'] ?? 'amazon',
            faceValue: $o['faceValue'] ?? 50.0,
            faceValueCurrency: 'GBP',
        );
    }

    /** @param iterable|callable $catalog */
    private function connector(string $key, $catalog, bool $configured = true): SupplierConnector
    {
        return new class($key, $catalog, $configured) implements SupplierConnector
        {
            public function __construct(private string $k, private $catalog, private bool $configured)
            {
            }

            public function key(): string { return $this->k; }
            public function displayName(): string { return ucfirst($this->k); }
            public function isConfigured(): bool { return $this->configured; }
            public function getProductById(string $s): ?SupplierProductData { return null; }
            public function checkBalance(): array { return []; }
            public function getInvoices(CarbonInterface $a, CarbonInterface $b): array { return []; }
            public function placeOrder(string $s, int $q, string $k, array $c = []): \App\Services\Suppliers\Data\SupplierOrderResult
            {
                return \App\Services\Suppliers\Data\SupplierOrderResult::failed('not used');
            }

            public function getCatalog(array $filters = []): iterable
            {
                $this->page = max(1, (int) ($filters['start_page'] ?? 1));

                return is_callable($this->catalog) ? ($this->catalog)($filters) : $this->catalog;
            }

            public int $page = 1;

            public function catalogPosition(): int { return $this->page + 1; }
        };
    }

    private function runSync(SupplierConnector $connector, array $filters = []): void
    {
        $this->app->instance(SupplierRegistry::class, new SupplierRegistry([$connector]));

        (new SyncSupplierCatalogJob($connector->key(), $filters))->handle(
            app(SupplierRegistry::class),
            app(CurrencyConverter::class),
            app(\App\Services\AdminAlertService::class),
        );
    }

    // ---------------------------------------------------------------- basics

    public function test_products_are_imported_into_the_unified_tables(): void
    {
        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'a', 'brand' => 'amazon']),
            $this->product(['sku' => 'b', 'brand' => 'zalando', 'region' => 'PL']),
        ]));

        $this->assertSame(2, Product::count());
        $this->assertSame(2, SupplierProductOffer::count());
        $this->assertSame('success', SyncLog::where('type', 'catalog_sync')->value('status'));
    }

    /** Re-running must update in place, not duplicate. */
    public function test_a_second_run_updates_rather_than_duplicating(): void
    {
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'cost' => 40.0])]));

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'cost' => 35.0])]));

        $this->assertSame(1, SupplierProductOffer::count());
        $this->assertSame(35.0, SupplierProductOffer::first()->cost_price);
    }

    /** The same product from two suppliers collapses to one unified row. */
    public function test_two_suppliers_carrying_one_product_share_a_unified_row(): void
    {
        $this->runSync($this->connector('supplier-a', [$this->product(['sku' => 'a-1'])]));
        $this->runSync($this->connector('supplier-b', [$this->product(['sku' => 'b-1', 'cost' => 38.0])]));

        $this->assertSame(1, Product::count(), 'Same product, one unified row');
        $this->assertSame(2, SupplierProductOffer::count(), 'One offer per supplier');
    }

    // -------------------------------------------------- failure containment

    /**
     * The plan's rule: "Never modify existing product data on a failed sync."
     *
     * A mark-all-stale-then-refresh approach would flag everything the run had not
     * yet reached as unavailable, emptying the storefront over an API blip.
     */
    public function test_a_mid_sync_failure_leaves_existing_stock_untouched(): void
    {
        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'a']),
            $this->product(['sku' => 'b', 'brand' => 'zalando']),
        ]));

        $this->assertSame(2, SupplierProductOffer::where('stock_available', true)->count());

        // A run that yields one product and then dies.
        $this->runSync($this->connector('relograde', function () {
            yield $this->product(['sku' => 'a']);
            throw new \RuntimeException('supplier went away');
        }));

        $this->assertSame(
            2,
            SupplierProductOffer::where('stock_available', true)->count(),
            'A failed sync must not mark surviving products out of stock'
        );
    }

    public function test_a_failed_sync_raises_an_alert_and_is_logged(): void
    {
        $this->runSync($this->connector('relograde', function () {
            throw new \RuntimeException('API down');
            yield;
        }));

        $this->assertSame('failed', SyncLog::where('type', 'catalog_sync')->value('status'));
        $this->assertSame(1, AdminAlert::where('type', AdminAlert::TYPE_SYNC_FAILED)->count());
    }

    /** Rate limiting is back-pressure, not a fault — no alert, keeps what it got. */
    public function test_rate_limiting_pauses_without_raising_an_alert(): void
    {
        // Faked because a pause now queues its own continuation, and the sync driver
        // would run it here and then pause again, and again.
        Queue::fake();

        $this->runSync($this->connector('relograde', function () {
            yield $this->product(['sku' => 'a']);
            throw new SupplierRateLimitException('relograde', 30);
        }));

        $this->assertSame(1, SupplierProductOffer::count(), 'Products fetched before the limit are kept');
        $this->assertSame(0, AdminAlert::count(), 'Throttling is expected, not alertable');
    }

    /** One bad product must not abort the catalog. */
    public function test_an_unusable_product_is_skipped_and_the_rest_import(): void
    {
        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'a']),
            $this->product(['sku' => '', 'brand' => '']),
            $this->product(['sku' => 'c', 'brand' => 'zalando']),
        ]));

        $this->assertSame(2, SupplierProductOffer::count());
        $this->assertSame('success', SyncLog::where('type', 'catalog_sync')->value('status'));
    }

    // --------------------------------------------------- what makes a product

    /**
     * Two different games must never share a catalogue row.
     *
     * Keybin reports the *publisher* as a game's brand, and identity was built from
     * the brand. Every Paradox title on Steam GLOBAL therefore collapsed into one
     * row: ninety-nine different games behind a row called "Cities: Skylines",
     * priced from 27 cents to 37 euros. Buying it routed to the cheapest, which is
     * a customer receiving a different game.
     */
    public function test_two_games_from_one_publisher_are_separate_products(): void
    {
        $this->runSync($this->connector('keybin', [
            $this->game('Cities: Skylines Steam Key GLOBAL', 'paradox interactive', 'a'),
            $this->game('Stellaris Steam Key GLOBAL', 'paradox interactive', 'b'),
        ]));

        $this->assertSame(2, Product::count(), 'Two titles, two rows');
        $this->assertSame(1, Product::where('name', 'like', 'Cities%')->first()->supplierOffers()->count());
    }

    /** The same game phrased differently by two suppliers is still one product. */
    public function test_one_game_described_two_ways_is_a_single_product(): void
    {
        $this->runSync($this->connector('keybin', [
            $this->game('Cities: Skylines Steam Key GLOBAL', 'paradox interactive', 'a'),
        ]));

        $this->runSync($this->connector('codeswholesale', [
            $this->game('Cities: Skylines (PC) - Steam Key - GLOBAL', 'paradox', 'b'),
        ]));

        $this->assertSame(1, Product::count(), 'One game, one row, two suppliers to choose between');
        $this->assertSame(2, Product::first()->supplierOffers()->count());
    }

    /** An edition is a different product and must keep its own row. */
    public function test_a_deluxe_edition_is_its_own_product(): void
    {
        $this->runSync($this->connector('keybin', [
            $this->game('Cities: Skylines Steam Key GLOBAL', 'paradox interactive', 'a'),
            $this->game('Cities: Skylines Deluxe Edition Steam Key GLOBAL', 'paradox interactive', 'b'),
        ]));

        $this->assertSame(2, Product::count());
    }

    /** Cards keep the brand-and-amount identity, which was always right for them. */
    public function test_two_suppliers_selling_the_same_card_still_share_a_row(): void
    {
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'brand' => 'amazon'])]));
        $this->runSync($this->connector('zendit', [$this->product(['sku' => 'b', 'brand' => 'amazon'])]));

        $this->assertSame(1, Product::count());
        $this->assertSame(2, Product::first()->supplierOffers()->count());
    }

    /** A game key shaped like the real thing. */
    private function game(string $name, string $publisher, string $sku): SupplierProductData
    {
        return new SupplierProductData(
            supplierSku: $sku,
            name: $name,
            costPrice: 10.0,
            currency: 'EUR',
            inStock: true,
            productType: 'Game Key',
            region: 'GLOBAL',
            platform: 'STEAM',
            brand: $publisher,
            faceValue: null,
            faceValueCurrency: null,
        );
    }

    // ------------------------------------------------------------- retiring

    /** After a complete run, an absent product really is gone. */
    public function test_products_missing_from_a_complete_run_are_marked_out_of_stock(): void
    {
        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'a']),
            $this->product(['sku' => 'b', 'brand' => 'zalando']),
        ]));

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a'])]));

        $this->assertTrue(SupplierProductOffer::where('supplier_sku', 'a')->value('stock_available'));
        $this->assertFalse(
            (bool) SupplierProductOffer::where('supplier_sku', 'b')->value('stock_available'),
            'A product absent from a completed sync is no longer carried'
        );
    }

    public function test_retiring_only_touches_the_supplier_being_synced(): void
    {
        $this->runSync($this->connector('supplier-a', [$this->product(['sku' => 'a-1'])]));
        $this->runSync($this->connector('supplier-b', [$this->product(['sku' => 'b-1', 'brand' => 'zalando'])]));

        // supplier-a syncs again with nothing; supplier-b must be unaffected.
        $this->runSync($this->connector('supplier-a', []));

        $this->assertTrue(
            (bool) SupplierProductOffer::where('supplier_key', 'supplier-b')->value('stock_available')
        );
    }

    // ------------------------------------------------------------- currency

    public function test_usd_prices_are_comparable_directly(): void
    {
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'cost' => 40.0, 'currency' => 'USD'])]));

        $this->assertSame(40.0, SupplierProductOffer::first()->cost_price_usd);
    }

    public function test_a_known_rate_is_converted(): void
    {
        config(['services.currency_rates' => ['EUR' => 2.0]]);

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'cost' => 40.0, 'currency' => 'EUR'])]));

        $this->assertSame(20.0, SupplierProductOffer::first()->cost_price_usd);
    }

    /**
     * An unknown rate must not be guessed at. The offer is stored so it is visible,
     * but stays out of price comparison rather than being ranked on a made-up
     * number — that would route real orders to the wrong supplier.
     */
    public function test_an_unknown_rate_is_left_null_rather_than_invented(): void
    {
        config(['services.currency_rates' => []]);

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'cost' => 40.0, 'currency' => 'HUF'])]));

        $offer = SupplierProductOffer::first();

        $this->assertNotNull($offer, 'The offer is still recorded');
        $this->assertNull($offer->cost_price_usd, 'No rate means no comparable price');
    }

    /**
     * A supplier that states no currency at all.
     *
     * Found in the staging logs: toUsd() is typed to a string, so a null currency
     * threw inside the offer write, the product was logged as "could not be stored"
     * and dropped from the catalogue entirely. Roughly one in twenty Relograde
     * products arrive this way, so the catalogue was quietly short of them.
     */
    public function test_a_product_with_no_currency_is_still_catalogued(): void
    {
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'cost' => 40.0, 'currency' => null])]));

        $offer = SupplierProductOffer::first();

        $this->assertNotNull($offer, 'The offer is recorded even without a currency');
        $this->assertNull($offer->currency);
        $this->assertNull($offer->cost_price_usd, 'And has no comparable price, rather than a guessed one');
        $this->assertSame(40.0, (float) $offer->cost_price, 'What the supplier charges is still known');
        $this->assertTrue($offer->is_paused, 'But it is never selected for a purchase');
        $this->assertStringContainsString('did not state a currency', $offer->paused_reason);
    }

    /** And it starts selling again by itself once the supplier says what it costs in. */
    public function test_an_offer_resumes_when_the_supplier_states_a_currency(): void
    {
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'currency' => null])]));
        $this->assertTrue(SupplierProductOffer::first()->is_paused);

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'currency' => 'EUR'])]));

        $offer = SupplierProductOffer::first()->fresh();

        $this->assertFalse($offer->is_paused);
        $this->assertNull($offer->paused_reason);
    }

    /** An operator's own pause is theirs, and a sync does not quietly undo it. */
    public function test_a_sync_does_not_lift_a_pause_someone_else_applied(): void
    {
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'currency' => 'EUR'])]));

        SupplierProductOffer::first()->update(['is_paused' => true, 'paused_reason' => 'Paused by an operator.']);

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a', 'currency' => 'EUR'])]));

        $this->assertTrue(SupplierProductOffer::first()->is_paused);
    }

    public function test_converter_reports_what_it_knows(): void
    {
        $fx = new CurrencyConverter(rates: ['EUR' => 0.9]);

        $this->assertTrue($fx->knows('USD'));
        $this->assertTrue($fx->knows('eur'));
        $this->assertFalse($fx->knows('HUF'));
        $this->assertNull($fx->toUsd(10.0, 'HUF'));
    }

    // ------------------------------------------------------- fee buffer

    /**
     * The mid-market rate is not what actually leaves the account once the payment
     * rail takes its cut, so converted costs carry a deliberate margin of safety.
     * The client asked for 2-3%.
     */
    public function test_the_buffer_makes_converted_costs_pessimistic(): void
    {
        config(['services.currency.buffer_percent' => 2.5]);

        $fx = new CurrencyConverter(rates: ['EUR' => 2.0]);

        // 40 EUR at 2.0 per USD is 20 USD, plus 2.5% = 20.50.
        $this->assertSame(20.50, $fx->toUsd(40.0, 'EUR'));
        $this->assertSame(2.5, $fx->bufferPercent());
    }

    /** Converting USD to USD moves no money, so no fee applies. */
    public function test_the_buffer_is_not_applied_to_the_base_currency(): void
    {
        config(['services.currency.buffer_percent' => 2.5]);

        $this->assertSame(40.0, (new CurrencyConverter())->toUsd(40.0, 'USD'));
    }

    public function test_the_buffer_is_configurable(): void
    {
        config(['services.currency.buffer_percent' => 10]);

        $this->assertSame(22.0, (new CurrencyConverter(rates: ['EUR' => 2.0]))->toUsd(40.0, 'EUR'));
    }

    // ------------------------------------------------------------ skipping

    public function test_an_unconfigured_supplier_is_skipped_silently(): void
    {
        $this->runSync($this->connector('relograde', [$this->product()], configured: false));

        $this->assertSame(0, SupplierProductOffer::count());
        $this->assertSame(0, SyncLog::where('type', 'catalog_sync')->count());
    }

    public function test_filters_reach_the_connector(): void
    {
        $seen = null;

        $this->runSync($this->connector('relograde', function ($filters) use (&$seen) {
            $seen = $filters;

            return [];
        }), ['brand' => 'amazon']);

        $this->assertSame(['brand' => 'amazon'], $seen);
    }

    public function test_a_recovered_sync_clears_the_outage_alert(): void
    {
        $this->runSync($this->connector('relograde', function () {
            throw new \RuntimeException('down');
            yield;
        }));

        app(\App\Services\AdminAlertService::class)->supplierOutage('relograde', 'unreachable');
        $this->assertSame(1, AdminAlert::where('type', AdminAlert::TYPE_SUPPLIER_OUTAGE)->active()->count());

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a'])]));

        $this->assertSame(0, AdminAlert::where('type', AdminAlert::TYPE_SUPPLIER_OUTAGE)->active()->count());
    }

    // ------------------------------------------------------- new stock arriving

    /**
     * New products raise a dashboard alert.
     *
     * Requested by the client: new stock is revenue sitting unlisted until someone
     * looks at it, and the count was previously written only to a log line.
     */
    public function test_new_products_raise_an_alert(): void
    {
        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'new-1']),
            $this->product(['sku' => 'new-2']),
        ]));

        $alert = AdminAlert::where('type', AdminAlert::TYPE_NEW_PRODUCTS)->sole();

        $this->assertSame(AdminAlert::SEVERITY_INFO, $alert->severity, 'New stock is news, not a problem');
        $this->assertSame(2, $alert->context['count']);
        $this->assertStringContainsString('Relograde', $alert->title);
    }

    /** A run that adds nothing must not raise anything. */
    public function test_no_alert_when_nothing_new_arrived(): void
    {
        $connector = $this->connector('relograde', [$this->product(['sku' => 'a'])]);

        $this->runSync($connector);
        AdminAlert::query()->delete();
        $this->runSync($connector);

        $this->assertSame(0, AdminAlert::where('type', AdminAlert::TYPE_NEW_PRODUCTS)->count());
    }

    /**
     * Deduped per supplier per day, so a supplier syncing every three hours leaves
     * one alert that counts up rather than eight competing for attention.
     */
    public function test_repeat_arrivals_fold_into_one_alert_for_the_day(): void
    {
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'x-1'])]));
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'x-2'])]));

        $this->assertSame(1, AdminAlert::where('type', AdminAlert::TYPE_NEW_PRODUCTS)->count());
        $this->assertSame(2, AdminAlert::where('type', AdminAlert::TYPE_NEW_PRODUCTS)->sole()->occurrences);
    }

    // ------------------------------------------------- resuming a rate-limited run

    /**
     * A rate-limited run must continue where it stopped.
     *
     * It used to release the same job, whose walk always began at page one, so a
     * throttled supplier re-imported its opening pages indefinitely. Keybin spent
     * six hours covering about two percent of its catalogue that way.
     */
    public function test_a_rate_limited_sync_queues_a_resume_from_where_it_stopped(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $connector = new class extends \App\Services\Suppliers\Connectors\KeybinConnector
        {
            public function isConfigured(): bool { return true; }

            public function getCatalog(array $filters = []): iterable
            {
                $this->catalogPosition = 7;

                yield from [];

                throw new SupplierRateLimitException('keybin', 30);
            }
        };

        $this->app->instance(SupplierRegistry::class, new SupplierRegistry([$connector]));

        (new SyncSupplierCatalogJob('keybin'))->handle(
            app(SupplierRegistry::class),
            app(CurrencyConverter::class),
            app(\App\Services\AdminAlertService::class),
        );

        \Illuminate\Support\Facades\Queue::assertPushed(
            SyncSupplierCatalogJob::class,
            fn ($job) => ($job->filters['start_page'] ?? null) === 7
        );
    }

    /**
     * The bug this guard exists for.
     *
     * A resumed run only sees the pages it walked, so retiring everything it did not
     * see would delete every offer an earlier slice had already imported.
     */
    public function test_a_resumed_run_never_retires_offers_it_did_not_look_at(): void
    {
        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'from-page-one']),
            $this->product(['sku' => 'also-page-one', 'brand' => 'zalando']),
        ]));

        $this->assertSame(2, SupplierProductOffer::where('stock_available', true)->count());

        // A later slice that legitimately sees only its own page.
        $this->runSync(
            $this->connector('relograde', [$this->product(['sku' => 'from-page-nine', 'brand' => 'apple'])]),
            ['start_page' => 9]
        );

        $this->assertSame(
            3,
            SupplierProductOffer::where('stock_available', true)->count(),
            'The earlier pages must survive a resumed slice'
        );
    }

    // ------------------------------------------------------- slicing a walk

    /**
     * A catalogue too big for one job hands over instead of being killed.
     *
     * Keybin's walk was dying on the worker's timeout, which is a signal the job
     * cannot catch: seven failed jobs, and 7,424 game keys left with no artwork at
     * all while the sync log showed nothing wrong.
     */
    public function test_a_walk_too_long_for_one_job_hands_over_to_the_next(): void
    {
        Queue::fake();
        config(['services.sync.slice_seconds' => 0]);

        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'a']),
            $this->product(['sku' => 'b', 'brand' => 'zalando']),
        ]));

        Queue::assertPushed(SyncSupplierCatalogJob::class, function ($job) {
            return $job->supplierKey === 'relograde' && ($job->filters['start_page'] ?? null) === 2;
        });

        $this->assertSame('skipped', SyncLog::where('type', 'catalog_sync')->value('status'),
            'A hand-off is a pause, not a failure somebody has to investigate');
    }

    /** What one slice imported stays imported. */
    public function test_a_hand_off_keeps_what_it_already_wrote(): void
    {
        Queue::fake();

        // Long enough for the first product, short enough to stop before the second.
        config(['services.sync.slice_seconds' => 0.05]);

        $this->runSync($this->connector('relograde', function () {
            yield $this->product(['sku' => 'a']);
            usleep(60_000);
            yield $this->product(['sku' => 'b', 'brand' => 'zalando']);
        }));

        $this->assertSame(1, SupplierProductOffer::count());
    }

    /**
     * One walk per supplier at a time.
     *
     * Every pause dispatches a continuation, so a second walk started while one is in
     * flight forks rather than queues. Four Zendit chains ended up interleaving, each
     * resuming from its own page and all competing for the same rate limit, so most
     * slices imported nothing at all.
     */
    public function test_a_second_walk_will_not_start_while_one_is_in_progress(): void
    {
        Queue::fake();
        config(['services.sync.slice_seconds' => 0]);

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a'])]));

        // The first walk paused and handed over, so it still holds the supplier.
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'b'])]));

        $this->assertSame(
            1,
            SyncLog::where('type', 'catalog_sync')->count(),
            'The second walk should decline to start rather than run alongside the first'
        );
    }

    /** A continuation is the same walk, so it is never turned away. */
    public function test_a_continuation_of_the_same_walk_is_allowed_through(): void
    {
        Queue::fake();

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a'])]));

        $this->runSync(
            $this->connector('relograde', [$this->product(['sku' => 'b', 'brand' => 'zalando'])]),
            ['holds_lock' => true, 'start_page' => 2],
        );

        $this->assertSame(2, SupplierProductOffer::count(), 'Both slices imported');
    }

    /** A finished walk frees the supplier immediately. */
    public function test_a_completed_walk_releases_the_supplier(): void
    {
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a'])]));
        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'b', 'brand' => 'zalando'])]));

        $this->assertSame(2, SyncLog::where('type', 'catalog_sync')->count(),
            'A walk that ran to the end must not block the next one');
    }

    /**
     * Only one supplier walks at a time, across the whole system.
     *
     * Four connectors walking at once is four sets of rate limits being pushed
     * together, which is what filled the log with pauses. A supplier that arrives
     * while another is walking waits its turn rather than being dropped.
     */
    public function test_a_second_supplier_waits_its_turn(): void
    {
        Queue::fake();
        config(['services.sync.slice_seconds' => 0]);

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a'])]));

        // Keybin arrives while relograde is mid-walk.
        $this->runSync($this->connector('keybin', [$this->product(['sku' => 'b', 'brand' => 'zalando'])]));

        $this->assertSame(
            0,
            SyncLog::where('provider', 'keybin')->count(),
            'The second supplier should not start while another is walking'
        );

        $this->assertContains(
            'keybin',
            \Illuminate\Support\Facades\Cache::get('sync:pending', []),
            'It should be queued rather than dropped'
        );
    }

    /** And the one that finishes starts whoever was waiting. */
    public function test_a_finished_walk_starts_the_next_supplier(): void
    {
        Queue::fake();

        \Illuminate\Support\Facades\Cache::put('sync:pending', ['keybin'], now()->addHour());

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'a'])]));

        Queue::assertPushed(SyncSupplierCatalogJob::class,
            fn ($job) => $job->supplierKey === 'keybin');

        $this->assertSame(
            [],
            \Illuminate\Support\Facades\Cache::get('sync:pending', []),
            'It comes off the waiting list once started'
        );
    }

    /** A walk split across slices must not retire its own earlier pages. */
    public function test_the_last_slice_of_a_walk_retires_only_what_the_walk_never_saw(): void
    {
        // A first full walk, so there is something to retire later.
        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'kept']),
            $this->product(['sku' => 'dropped', 'brand' => 'zalando']),
        ]));

        $this->assertSame(2, SupplierProductOffer::where('stock_available', true)->count());

        // The next walk, in two slices, and the supplier has stopped listing one.
        $runId = 'walk-two';

        $this->runSync(
            $this->connector('relograde', [$this->product(['sku' => 'kept'])]),
            ['run_id' => $runId, 'walked_from_start' => true, 'start_page' => 1],
        );

        $this->assertTrue(
            SupplierProductOffer::where('supplier_sku', 'dropped')->value('stock_available') == false,
            'The offer the walk never saw is retired'
        );

        $this->assertTrue(
            SupplierProductOffer::where('supplier_sku', 'kept')->value('stock_available') == true,
            'The offer an earlier slice of the same walk imported survives'
        );
    }

    /** A full run still retires what the supplier has genuinely dropped. */
    public function test_a_full_run_still_retires_missing_offers(): void
    {
        $this->runSync($this->connector('relograde', [
            $this->product(['sku' => 'kept']),
            $this->product(['sku' => 'dropped', 'brand' => 'zalando']),
        ]));

        $this->runSync($this->connector('relograde', [$this->product(['sku' => 'kept'])]));

        $this->assertSame(1, SupplierProductOffer::where('stock_available', true)->count());
    }

    // --------------------------------------------------------- face value

    /**
     * A new product always gets its face value from this run's own data —
     * this was never in question, only re-imports were.
     */
    public function test_a_new_product_is_created_with_its_face_value(): void
    {
        $this->runSync($this->connector('zendit', [
            $this->product(['sku' => 'a', 'faceValue' => 50.0]),
        ]));

        $this->assertSame(50.0, (float) Product::first()->face_value_amount);
        $this->assertSame('GBP', Product::first()->face_value_currency);
    }

    /**
     * The bug this covers: face_value_amount/currency were only ever written
     * inside firstOrCreate()'s create array, so an existing row kept whatever
     * value it was first created with — a Zendit row synced under commit
     * 1320109's predecessor (`price`, not `sendBenefits`) would never pick up
     * the corrected figure, however many times it re-synced.
     *
     * This exercises exactly that: the same identity re-arrives with a
     * currency correction that does not itself change the row's identity
     * (identityFor()/keyFor() bake the *amount* into unified_key for cards,
     * but not casing), so the second run must match and update the existing
     * row in place rather than leave it stale.
     */
    public function test_an_existing_product_picks_up_a_corrected_face_value_currency_on_resync(): void
    {
        $this->runSync($this->connector('zendit', [
            $this->product(['sku' => 'a', 'faceValue' => 50.0]),
        ]));

        $stale = Product::first();
        // Simulate the pre-fix row: same amount, but the currency the old
        // `price` block happened to carry, stored in whatever case it arrived.
        $stale->forceFill(['face_value_currency' => 'usd'])->saveQuietly();

        $this->runSync($this->connector('zendit', [
            $this->product(['sku' => 'a', 'faceValue' => 50.0]),
        ]));

        $this->assertSame(1, Product::count(), 'Same identity, must update in place, not duplicate');
        $this->assertSame('GBP', Product::first()->face_value_currency);
    }

    /**
     * A row that was manually edited by an operator must not be silently
     * overwritten by the next sync, same as every other backfill in this job.
     */
    public function test_an_edited_product_keeps_its_manually_set_face_value(): void
    {
        $this->runSync($this->connector('zendit', [
            $this->product(['sku' => 'a', 'faceValue' => 50.0]),
        ]));

        Product::first()->forceFill([
            'is_edited'           => true,
            'face_value_amount'   => 99.0,
            'face_value_currency' => 'EUR',
        ])->saveQuietly();

        $this->runSync($this->connector('zendit', [
            $this->product(['sku' => 'a', 'faceValue' => 50.0]),
        ]));

        $this->assertSame(99.0, (float) Product::first()->face_value_amount);
        $this->assertSame('EUR', Product::first()->face_value_currency);
    }

    /**
     * A known limitation, documented rather than silently left to be
     * rediscovered: cards identify by brand+region+platform+amount+currency
     * (Product::keyFor()), so when the face value itself changes between two
     * syncs of the same supplier SKU, the second run computes a different
     * unified_key and firstOrCreate() creates a second row instead of
     * matching the first. The backfill added for this fix only reaches a row
     * once it has already been matched by identity, so it cannot correct
     * this case — the stale row is left behind, orphaned of its offer, next
     * to a new row carrying the correct value. Fixing this would mean
     * changing how card identity is computed, which is out of scope here.
     */
    public function test_a_changed_face_value_creates_a_second_row_rather_than_updating_the_first(): void
    {
        $this->runSync($this->connector('zendit', [
            $this->product(['sku' => 'a', 'faceValue' => 50.0]),
        ]));

        $this->runSync($this->connector('zendit', [
            $this->product(['sku' => 'a', 'faceValue' => 45.0]),
        ]));

        $this->assertSame(2, Product::count());
    }
}
