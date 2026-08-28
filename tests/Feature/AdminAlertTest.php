<?php

namespace Tests\Feature;

use App\Models\AdminAlert;
use App\Models\SupplierProductOffer;
use App\Models\Product;
use App\Models\User;
use App\Services\AdminAlertService;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\Suppliers\SupplierRoutingEngine;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Operator alerting — plan section 12.
 */
class AdminAlertTest extends TestCase
{
    use RefreshDatabase;

    private AdminAlertService $alerts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alerts = app(AdminAlertService::class);
    }

    // ------------------------------------------------------------- dedupe

    /**
     * One persistent problem must stay one row. Without this, a product that no
     * supplier can fill raises an alert per incoming order and buries everything
     * else in the list.
     */
    public function test_repeat_alerts_increment_rather_than_pile_up(): void
    {
        foreach (range(1, 5) as $_) {
            $this->alerts->outOfStockEverywhere(42, 'Amazon 50 GBP');
        }

        $this->assertSame(1, AdminAlert::count());
        $this->assertSame(5, AdminAlert::first()->occurrences);
    }

    public function test_distinct_problems_raise_distinct_alerts(): void
    {
        $this->alerts->outOfStockEverywhere(1, 'Product One');
        $this->alerts->outOfStockEverywhere(2, 'Product Two');

        $this->assertSame(2, AdminAlert::count());
    }

    /** A problem coming back after someone acknowledged it is not dealt with. */
    public function test_recurrence_reopens_an_acknowledged_alert(): void
    {
        $alert = $this->alerts->outOfStockEverywhere(42, 'Amazon 50 GBP');
        $this->alerts->acknowledge($alert, 'ops@digvault.test');

        $this->assertSame(AdminAlert::STATUS_ACKNOWLEDGED, $alert->fresh()->status);

        $this->alerts->outOfStockEverywhere(42, 'Amazon 50 GBP');

        $this->assertSame(AdminAlert::STATUS_OPEN, $alert->fresh()->status);
        $this->assertSame(2, $alert->fresh()->occurrences);
    }

    /** Once resolved, the same problem recurring opens a fresh alert. */
    public function test_a_resolved_alert_is_not_revived(): void
    {
        $first = $this->alerts->outOfStockEverywhere(42, 'Amazon 50 GBP');
        $this->alerts->resolve($first);

        $second = $this->alerts->outOfStockEverywhere(42, 'Amazon 50 GBP');

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, AdminAlert::count());
        $this->assertSame(1, $second->occurrences);
    }

    // ------------------------------------------------------ self-resolution

    public function test_stock_returning_closes_the_out_of_stock_alert(): void
    {
        $this->alerts->outOfStockEverywhere(42, 'Amazon 50 GBP');

        $this->assertSame(1, AdminAlert::active()->count());

        $this->alerts->stockRestored(42);

        $this->assertSame(0, AdminAlert::active()->count());
    }

    public function test_wallet_topping_up_closes_the_low_balance_alert(): void
    {
        $this->alerts->walletLow('relograde', 12.50, 'EUR', 50.0);
        $this->assertSame(1, AdminAlert::active()->count());

        $this->alerts->walletRestored('relograde', 'eur');
        $this->assertSame(0, AdminAlert::active()->count());
    }

    /** Balances are per currency, so one being healthy must not clear another. */
    public function test_currencies_are_alerted_on_independently(): void
    {
        $this->alerts->walletLow('relograde', 5.00, 'EUR', 50.0);
        $this->alerts->walletLow('relograde', 2.00, 'USD', 50.0);

        $this->alerts->walletRestored('relograde', 'EUR');

        $active = AdminAlert::active()->get();
        $this->assertCount(1, $active);
        $this->assertSame('USD', $active->first()->context['currency']);
    }

    // ------------------------------------------------------------ severity

    public function test_money_related_conditions_are_critical(): void
    {
        $this->assertSame(AdminAlert::SEVERITY_CRITICAL, $this->alerts->orderFailed('G2G-1', 'all declined')->severity);
        $this->assertSame(AdminAlert::SEVERITY_CRITICAL, $this->alerts->orderNeedsReconciliation('G2G-2', 'relograde', 'timeout')->severity);
        $this->assertSame(AdminAlert::SEVERITY_CRITICAL, $this->alerts->walletLow('relograde', 1.0, 'EUR', 50.0)->severity);
        $this->assertSame(AdminAlert::SEVERITY_CRITICAL, $this->alerts->supplierRiskNotification('codeswholesale', 'SKU-1', 'risk up')->severity);

        $this->assertSame(AdminAlert::SEVERITY_WARNING, $this->alerts->outOfStockEverywhere(1, 'X')->severity);
        $this->assertSame(AdminAlert::SEVERITY_WARNING, $this->alerts->supplierOutage('zendit', 'unreachable')->severity);
    }

    public function test_reconciliation_alert_names_the_supplier_to_check(): void
    {
        $alert = $this->alerts->orderNeedsReconciliation('G2G-9', 'relograde', 'connection timed out');

        $this->assertStringContainsString('may already exist', $alert->message);
        $this->assertStringContainsString('relograde', $alert->message);
        $this->assertTrue($alert->isFinanciallySignificant());
    }

    // ------------------------------------------------- routing integration

    private function connector(string $key, callable $outcome): SupplierConnector
    {
        return new class($key, $outcome) implements SupplierConnector
        {
            public function __construct(private string $k, private $outcome)
            {
            }

            public function key(): string { return $this->k; }
            public function displayName(): string { return ucfirst($this->k); }
            public function isConfigured(): bool { return true; }
            public function getCatalog(array $f = []): iterable { return []; }
            public function getProductById(string $s): ?\App\Services\Suppliers\Data\SupplierProductData { return null; }
            public function checkBalance(): array { return []; }
            public function getInvoices(CarbonInterface $a, CarbonInterface $b): array { return []; }
            public function placeOrder(string $s, int $q, string $k, array $c = []): SupplierOrderResult
            {
                return ($this->outcome)();
            }
        };
    }

    private function productWithOffer(string $supplierKey): Product
    {
        $product = Product::create([
            'unified_key'             => 'k-'.$supplierKey,
            'name' => 'amazon',
            'name' => 'Amazon 50 GBP',
        ]);

        SupplierProductOffer::create([
            'product_id' => $product->id,
            'supplier_key'       => $supplierKey,
            'supplier_sku'       => 'sku',
            'cost_price'         => 10,
            'cost_price_usd'     => 10,
            'currency'           => 'USD',
        ]);

        return $product;
    }

    public function test_routing_raises_a_critical_alert_when_all_suppliers_decline(): void
    {
        $product = $this->productWithOffer('refuser');

        $engine = new SupplierRoutingEngine(
            new SupplierRegistry([$this->connector('refuser', fn () => SupplierOrderResult::failed('out of stock'))]),
            $this->alerts
        );

        $engine->fulfil($product->id, 1, 'G2G-100');

        $alert = AdminAlert::where('type', AdminAlert::TYPE_ORDER_FAILED)->first();

        $this->assertNotNull($alert);
        $this->assertSame(AdminAlert::SEVERITY_CRITICAL, $alert->severity);
        $this->assertStringContainsString('G2G-100', $alert->message);
    }

    public function test_routing_raises_a_reconciliation_alert_on_an_unconfirmed_response(): void
    {
        $product = $this->productWithOffer('silent');

        $engine = new SupplierRoutingEngine(
            new SupplierRegistry([$this->connector('silent', fn () => SupplierOrderResult::unknown('timed out'))]),
            $this->alerts
        );

        $engine->fulfil($product->id, 1, 'G2G-101');

        $alert = AdminAlert::where('type', AdminAlert::TYPE_ORDER_UNRESOLVED)->first();

        $this->assertNotNull($alert);
        $this->assertSame(AdminAlert::SEVERITY_CRITICAL, $alert->severity);
    }

    public function test_routing_raises_an_alert_when_nothing_is_in_stock(): void
    {
        $product = Product::create([
            'unified_key'             => 'none',
            'name' => 'amazon',
            'name' => 'Amazon 50 GBP',
        ]);

        $engine = new SupplierRoutingEngine(new SupplierRegistry([]), $this->alerts);
        $engine->fulfil($product->id, 1, 'G2G-102');

        $alert = AdminAlert::where('type', AdminAlert::TYPE_OUT_OF_STOCK)->first();

        $this->assertNotNull($alert);
        $this->assertStringContainsString('Amazon 50 GBP', $alert->message);
    }

    /** A successful order must not create noise. */
    public function test_a_successful_order_raises_nothing(): void
    {
        $product = $this->productWithOffer('winner');

        $engine = new SupplierRoutingEngine(
            new SupplierRegistry([$this->connector('winner', fn () => SupplierOrderResult::success('REF'))]),
            $this->alerts
        );

        $engine->fulfil($product->id, 1, 'G2G-103');

        $this->assertSame(0, AdminAlert::count());
    }

    // ------------------------------------------------------------ dashboard

    private function admin(): User
    {
        $u = User::create(['name' => 'A', 'email' => 'a@b.test', 'password' => bcrypt('x')]);
        $u->forceFill(['role' => 'admin'])->save();

        return $u;
    }

    private function url(string $path = ''): string
    {
        return '/'.config('admin.prefix').'/alerts'.$path;
    }

    public function test_dashboard_lists_active_alerts_critical_first(): void
    {
        $this->alerts->outOfStockEverywhere(1, 'A Warning Product');
        $this->alerts->orderFailed('G2G-CRIT', 'all declined');

        $response = $this->actingAs($this->admin())->get($this->url())->assertOk();

        $body = $response->getContent();
        $this->assertLessThan(
            strpos($body, 'A Warning Product'),
            strpos($body, 'Order could not be fulfilled'),
            'Critical alerts must be listed before warnings'
        );
    }

    public function test_dashboard_requires_authentication(): void
    {
        $this->get($this->url())->assertRedirect();
    }

    public function test_acknowledging_records_who_did_it(): void
    {
        $alert = $this->alerts->orderFailed('G2G-1', 'all declined');
        $admin = $this->admin();

        $this->actingAs($admin)
            ->postJson($this->url('/acknowledge'), ['alert_id' => $alert->id])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertSame(AdminAlert::STATUS_ACKNOWLEDGED, $alert->fresh()->status);
        $this->assertSame($admin->email, $alert->fresh()->acknowledged_by);
    }

    public function test_resolving_removes_an_alert_from_the_active_list(): void
    {
        $alert = $this->alerts->orderFailed('G2G-1', 'all declined');

        $this->actingAs($this->admin())
            ->postJson($this->url('/resolve'), ['alert_id' => $alert->id])
            ->assertOk();

        $this->assertSame(AdminAlert::STATUS_RESOLVED, $alert->fresh()->status);
        $this->assertSame(0, AdminAlert::active()->count());
    }

    public function test_acknowledge_rejects_an_unknown_alert(): void
    {
        $this->actingAs($this->admin())
            ->postJson($this->url('/acknowledge'), ['alert_id' => 999999])
            ->assertStatus(422);
    }
}
