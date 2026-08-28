<?php

namespace Tests\Feature;

use App\Models\SupplierProductOffer;
use App\Models\SupplierReliability;
use App\Models\Product;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Data\RoutingResult;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Exceptions\SupplierRateLimitException;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\Suppliers\SupplierRoutingEngine;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Least-cost routing — plan Phase 2a Step 5, including every edge case the plan
 * lists and the money-safety rule that governs fallback.
 */
class SupplierRoutingEngineTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = Product::create([
            'unified_key'             => Product::keyFor('amazon', 'GB', null, 50.0, 'GBP'),
            'name' => 'amazon',
            'brand_slug' => 'amazon',
            'region_code' => 'GB',
        ]);
    }

    private function offer(string $supplierKey, float $usd, array $overrides = []): SupplierProductOffer
    {
        return SupplierProductOffer::create(array_merge([
            'product_id' => $this->product->id,
            'supplier_key'       => $supplierKey,
            'supplier_sku'       => $supplierKey.'-sku',
            'cost_price'         => $usd,
            'cost_price_usd'     => $usd,
            'currency'           => 'USD',
        ], $overrides));
    }

    /** A connector whose placeOrder outcome is scripted. */
    private function connector(string $key, $outcome, bool $configured = true): SupplierConnector
    {
        return new class($key, $outcome, $configured) implements SupplierConnector
        {
            public int $orderCalls = 0;

            public function __construct(
                private string $k,
                private $outcome,
                private bool $configured
            ) {
            }

            public function key(): string { return $this->k; }
            public function displayName(): string { return ucfirst($this->k); }
            public function isConfigured(): bool { return $this->configured; }
            public function getCatalog(array $filters = []): iterable { return []; }
            public function getProductById(string $sku): ?\App\Services\Suppliers\Data\SupplierProductData { return null; }
            public function checkBalance(): array { return []; }
            public function getInvoices(CarbonInterface $from, CarbonInterface $to): array { return []; }

            public function placeOrder(string $sku, int $qty, string $key, array $ctx = []): SupplierOrderResult
            {
                $this->orderCalls++;

                if ($this->outcome instanceof \Throwable) {
                    throw $this->outcome;
                }

                return ($this->outcome)($sku, $qty, $key, $ctx);
            }
        };
    }

    private function engine(array $connectors): SupplierRoutingEngine
    {
        return new SupplierRoutingEngine(
            new SupplierRegistry($connectors),
            app(\App\Services\AdminAlertService::class),
        );
    }

    private static function succeeds(string $ref = 'REF'): callable
    {
        return fn () => SupplierOrderResult::success($ref, ['CODE-1']);
    }

    private static function refuses(string $why = 'out of stock'): callable
    {
        return fn () => SupplierOrderResult::failed($why);
    }

    private static function silent(string $why = 'timed out'): callable
    {
        return fn () => SupplierOrderResult::unknown($why);
    }

    // ------------------------------------------------------------- selection

    public function test_cheapest_in_stock_offer_is_selected(): void
    {
        $this->offer('expensive', 20.00);
        $this->offer('cheapest', 10.00);
        $this->offer('middle', 15.00);

        $engine = $this->engine([]);

        $this->assertSame('cheapest', $engine->cheapestOffer($this->product->id)->supplier_key);
    }

    public function test_paused_and_out_of_stock_offers_are_never_selected(): void
    {
        $this->offer('paused-cheap', 1.00, ['is_paused' => true, 'paused_reason' => 'risk postback']);
        $this->offer('no-stock-cheap', 2.00, ['stock_available' => false]);
        $this->offer('usable', 30.00);

        $this->assertSame('usable', $this->engine([])->cheapestOffer($this->product->id)->supplier_key);
    }

    /** Plan: "Price tie: prefer supplier with higher historical reliability". */
    public function test_price_tie_is_broken_by_reliability(): void
    {
        $this->offer('flaky', 10.00);
        $this->offer('dependable', 10.00);

        SupplierReliability::create([
            'supplier_key' => 'flaky', 'successful_orders' => 1, 'failed_orders' => 9,
        ]);
        SupplierReliability::create([
            'supplier_key' => 'dependable', 'successful_orders' => 10, 'failed_orders' => 0,
        ]);

        $this->assertSame('dependable', $this->engine([])->cheapestOffer($this->product->id)->supplier_key);
    }

    /** Reliability must not override price — it only breaks exact ties. */
    public function test_reliability_does_not_outrank_a_cheaper_price(): void
    {
        $this->offer('cheap-but-flaky', 10.00);
        $this->offer('dear-but-solid', 12.00);

        SupplierReliability::create(['supplier_key' => 'cheap-but-flaky', 'successful_orders' => 1, 'failed_orders' => 9]);
        SupplierReliability::create(['supplier_key' => 'dear-but-solid', 'successful_orders' => 50]);

        $this->assertSame('cheap-but-flaky', $this->engine([])->cheapestOffer($this->product->id)->supplier_key);
    }

    // ----------------------------------------------------------- fulfilment

    public function test_order_goes_to_the_cheapest_supplier(): void
    {
        $this->offer('cheapest', 10.00);
        $this->offer('pricier', 20.00);

        $cheap   = $this->connector('cheapest', self::succeeds('R1'));
        $pricier = $this->connector('pricier', self::succeeds('R2'));

        $result = $this->engine([$cheap, $pricier])->fulfil($this->product->id, 1, 'G2G-1');

        $this->assertTrue($result->successful());
        $this->assertSame('cheapest', $result->supplierKey);
        $this->assertSame(1, $cheap->orderCalls);
        $this->assertSame(0, $pricier->orderCalls, 'The pricier supplier must not be touched');
    }

    /** Plan: "Supplier API fails mid-order: fall back to next cheapest". */
    public function test_a_refusal_falls_through_to_the_next_cheapest(): void
    {
        $this->offer('cheapest', 10.00);
        $this->offer('pricier', 20.00);

        $cheap   = $this->connector('cheapest', self::refuses('out of stock'));
        $pricier = $this->connector('pricier', self::succeeds('R2'));

        $result = $this->engine([$cheap, $pricier])->fulfil($this->product->id, 1, 'G2G-2');

        $this->assertTrue($result->successful());
        $this->assertSame('pricier', $result->supplierKey);
        $this->assertSame(1, $pricier->orderCalls);
    }

    /**
     * The most important test here.
     *
     * A supplier that never answered may already have charged us. Falling through
     * to the next cheapest would buy the same item twice for one sale — the same
     * class of bug as the webhook double-spend, one layer down.
     */
    public function test_an_unconfirmed_response_stops_routing_instead_of_falling_through(): void
    {
        $this->offer('cheapest', 10.00);
        $this->offer('pricier', 20.00);

        $cheap   = $this->connector('cheapest', self::silent('connection timed out'));
        $pricier = $this->connector('pricier', self::succeeds('R2'));

        $result = $this->engine([$cheap, $pricier])->fulfil($this->product->id, 1, 'G2G-3');

        $this->assertSame(RoutingResult::STATUS_NEEDS_MANUAL, $result->status);
        $this->assertSame(0, $pricier->orderCalls, 'Must not buy elsewhere while an order may already exist');
        $this->assertTrue($result->requiresAdminAttention());
        $this->assertStringContainsString('may already exist', $result->message);
    }

    /** An exception escaping a connector is silence too — same rule applies. */
    public function test_an_exception_from_a_connector_also_stops_routing(): void
    {
        $this->offer('cheapest', 10.00);
        $this->offer('pricier', 20.00);

        $cheap   = $this->connector('cheapest', new \RuntimeException('socket closed'));
        $pricier = $this->connector('pricier', self::succeeds());

        $result = $this->engine([$cheap, $pricier])->fulfil($this->product->id, 1, 'G2G-4');

        $this->assertSame(RoutingResult::STATUS_NEEDS_MANUAL, $result->status);
        $this->assertSame(0, $pricier->orderCalls);
    }

    /**
     * A throttle refusal is different: nothing was sent, so the next supplier is
     * safe to try.
     */
    public function test_a_throttled_supplier_is_skipped_and_routing_continues(): void
    {
        $this->offer('throttled', 10.00);
        $this->offer('available', 20.00);

        $throttled = $this->connector('throttled', new SupplierRateLimitException('throttled', 30));
        $available = $this->connector('available', self::succeeds());

        $result = $this->engine([$throttled, $available])->fulfil($this->product->id, 1, 'G2G-5');

        $this->assertTrue($result->successful());
        $this->assertSame('available', $result->supplierKey);
    }

    /** Plan: "All suppliers out of stock: mark listing out of stock, alert admin". */
    public function test_no_available_offer_is_reported_rather_than_guessed(): void
    {
        $this->offer('gone', 10.00, ['stock_available' => false]);

        $result = $this->engine([])->fulfil($this->product->id, 1, 'G2G-6');

        $this->assertSame(RoutingResult::STATUS_NO_OFFER, $result->status);
        $this->assertTrue($result->requiresAdminAttention());
    }

    /** Plan: "If all suppliers fail: mark order pending, alert admin". */
    public function test_all_suppliers_refusing_ends_as_exhausted(): void
    {
        $this->offer('a', 10.00);
        $this->offer('b', 20.00);

        $result = $this->engine([
            $this->connector('a', self::refuses()),
            $this->connector('b', self::refuses()),
        ])->fulfil($this->product->id, 1, 'G2G-7');

        $this->assertSame(RoutingResult::STATUS_EXHAUSTED, $result->status);
        $this->assertFalse($result->successful());
        $this->assertTrue($result->requiresAdminAttention());
        $this->assertCount(2, $result->attempts);
    }

    public function test_unconfigured_and_unregistered_suppliers_are_skipped(): void
    {
        $this->offer('not-registered', 5.00);
        $this->offer('no-credentials', 10.00);
        $this->offer('usable', 20.00);

        $result = $this->engine([
            $this->connector('no-credentials', self::succeeds(), configured: false),
            $this->connector('usable', self::succeeds('R')),
        ])->fulfil($this->product->id, 1, 'G2G-8');

        $this->assertTrue($result->successful());
        $this->assertSame('usable', $result->supplierKey);

        $statuses = collect($result->attempts)->pluck('status', 'supplier');
        $this->assertSame('skipped', $statuses['not-registered']);
        $this->assertSame('skipped', $statuses['no-credentials']);
    }

    // ---------------------------------------------------------- reliability

    public function test_outcomes_are_recorded_against_each_supplier(): void
    {
        $this->offer('refuser', 10.00);
        $this->offer('winner', 20.00);

        $this->engine([
            $this->connector('refuser', self::refuses()),
            $this->connector('winner', self::succeeds()),
        ])->fulfil($this->product->id, 1, 'G2G-9');

        $this->assertSame(1, SupplierReliability::forSupplier('refuser')->failed_orders);
        $this->assertSame(1, SupplierReliability::forSupplier('winner')->successful_orders);
    }

    public function test_an_unconfirmed_response_is_recorded_separately_from_a_refusal(): void
    {
        $this->offer('silent', 10.00);

        $this->engine([$this->connector('silent', self::silent())])
            ->fulfil($this->product->id, 1, 'G2G-10');

        $stats = SupplierReliability::forSupplier('silent');

        $this->assertSame(1, $stats->indeterminate_orders);
        $this->assertSame(0, $stats->failed_orders, 'Silence is not the same as a clean refusal');
    }

    public function test_a_supplier_with_no_history_is_neither_trusted_nor_punished(): void
    {
        $this->assertSame(0.5, (new SupplierReliability())->score());
    }

    public function test_silence_costs_a_supplier_more_than_a_refusal(): void
    {
        $refuser = new SupplierReliability(['successful_orders' => 8, 'failed_orders' => 2]);
        $silent  = new SupplierReliability(['successful_orders' => 8, 'indeterminate_orders' => 2]);

        $this->assertGreaterThan($silent->score(), $refuser->score());
    }

    public function test_context_reaches_the_connector(): void
    {
        $this->offer('telecom', 10.00);

        $seen = null;
        $connector = $this->connector('telecom', function ($sku, $qty, $key, $ctx) use (&$seen) {
            $seen = $ctx;

            return SupplierOrderResult::success('R');
        });

        $this->engine([$connector])->fulfil($this->product->id, 1, 'G2G-11', ['phone' => '+441234567890']);

        $this->assertSame('+441234567890', $seen['phone'] ?? null);
    }
}
