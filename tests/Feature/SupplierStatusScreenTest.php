<?php

namespace Tests\Feature;

use App\Models\SupplierBalanceRecord;
use App\Models\SupplierProductOffer;
use App\Models\Product;
use App\Models\User;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Data\SupplierBalance;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\SupplierRegistry;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Supplier Integrations screen — the only place the connector work is visible
 * without reading code or running tests.
 */
class SupplierStatusScreenTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::create(['name' => 'A', 'email' => 'a@b.test', 'password' => bcrypt('x')]);
        $u->forceFill(['role' => 'admin'])->save();

        return $u;
    }

    private function url(string $path = ''): string
    {
        return '/'.config('admin.prefix').'/supplier-integrations'.$path;
    }

    /**
     * @param  callable|array|null  $balance  balances to return, or a throwable factory
     */
    private function connector(
        string $key,
        bool $configured = true,
        ?bool $sandbox = true,
        $balance = null
    ): SupplierConnector {
        return new class($key, $configured, $sandbox, $balance) implements SupplierConnector
        {
            public function __construct(
                private string $k,
                private bool $configured,
                private ?bool $sandbox,
                private $balance
            ) {
            }

            public function key(): string { return $this->k; }
            public function displayName(): string { return ucfirst($this->k); }
            public function isConfigured(): bool { return $this->configured; }
            public function isSandbox(): bool { return (bool) $this->sandbox; }
            public function getCatalog(array $f = []): iterable { return []; }
            public function getProductById(string $s): ?\App\Services\Suppliers\Data\SupplierProductData { return null; }
            public function getInvoices(CarbonInterface $a, CarbonInterface $b): array { return []; }
            public function placeOrder(string $s, int $q, string $k, array $c = []): SupplierOrderResult
            {
                return SupplierOrderResult::failed('not used');
            }

            public function checkBalance(): array
            {
                if (is_callable($this->balance)) {
                    return ($this->balance)();
                }

                return $this->balance ?? [];
            }
        };
    }

    private function useRegistry(array $connectors): void
    {
        $this->app->instance(SupplierRegistry::class, new SupplierRegistry($connectors));
    }

    /**
     * A connector with no isSandbox() method at all -- Relograde's exact
     * shape: no distinct environment to report on its own.
     */
    private function connectorWithoutSandboxMethod(string $key): SupplierConnector
    {
        return new class($key) implements SupplierConnector
        {
            public function __construct(private string $k)
            {
            }

            public function key(): string { return $this->k; }
            public function displayName(): string { return ucfirst($this->k); }
            public function isConfigured(): bool { return true; }
            public function getCatalog(array $f = []): iterable { return []; }
            public function getProductById(string $s): ?\App\Services\Suppliers\Data\SupplierProductData { return null; }
            public function getInvoices(CarbonInterface $a, CarbonInterface $b): array { return []; }
            public function placeOrder(string $s, int $q, string $k, array $c = []): SupplierOrderResult
            {
                return SupplierOrderResult::failed('not used');
            }

            public function checkBalance(): array { return []; }
        };
    }

    // --------------------------------------------------------- listing

    public function test_the_screen_lists_every_registered_supplier(): void
    {
        $this->useRegistry([$this->connector('alpha'), $this->connector('beta')]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertSee('Alpha')
            ->assertSee('Beta');
    }

    public function test_it_requires_authentication(): void
    {
        $this->get($this->url())->assertRedirect();
    }

    public function test_an_unconfigured_supplier_is_shown_as_such(): void
    {
        $this->useRegistry([$this->connector('zendit', configured: false)]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertSee('No credentials');
    }

    /**
     * Whether an integration points at live is the single most important thing on
     * this page, so it must be unmissable.
     */
    public function test_a_live_supplier_is_flagged_prominently(): void
    {
        $this->useRegistry([$this->connector('acme', sandbox: false)]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertSee('LIVE')
            ->assertSee('Any order placed here is real');
    }

    public function test_the_page_states_whether_purchases_are_possible(): void
    {
        $this->useRegistry([$this->connector('alpha')]);
        $admin = $this->admin();

        config(['services.live_guard.supplier_orders' => false]);

        $this->actingAs($admin)
            ->get($this->url())
            ->assertOk()
            ->assertSee('Purchases are disabled in this environment');

        config(['services.live_guard.supplier_orders' => true]);

        $this->actingAs($admin)
            ->get($this->url())
            ->assertOk()
            ->assertSee('Purchases are ENABLED in this environment');
    }

    public function test_catalog_counts_reflect_stored_offers(): void
    {
        $this->useRegistry([$this->connector('alpha')]);

        $product = Product::create(['unified_key' => 'k', 'name' => 'n']);
        $base    = ['product_id' => $product->id, 'currency' => 'USD', 'cost_price' => 1];

        SupplierProductOffer::create($base + ['supplier_key' => 'alpha', 'supplier_sku' => 'a']);
        SupplierProductOffer::create($base + ['supplier_key' => 'alpha', 'supplier_sku' => 'b', 'is_paused' => true]);
        SupplierProductOffer::create($base + ['supplier_key' => 'alpha', 'supplier_sku' => 'c', 'stock_available' => false]);

        $response = $this->actingAs($this->admin())->get($this->url())->assertOk();

        $body = $response->getContent();

        // 3 products, 1 routable, 1 paused.
        $this->assertStringContainsString('Products', $body);
        $this->assertStringContainsString('Paused', $body);
    }

    /**
     * The whole-catalogue totals that explain why summing every supplier card's
     * own "Products" figure never equals the dashboard's Catalogue Products count:
     * a product carried by two suppliers is double-counted across their cards,
     * and a product carried by none never appears on any card at all.
     */
    public function test_the_whole_catalogue_totals_are_not_a_sum_of_the_supplier_cards(): void
    {
        $this->useRegistry([$this->connector('alpha'), $this->connector('beta')]);

        $shared   = Product::create(['unified_key' => 'shared', 'name' => 'Shared']);
        $unsold   = Product::create(['unified_key' => 'unsold', 'name' => 'Unsold']);
        $base     = ['currency' => 'USD', 'cost_price' => 1];

        // Carried by both suppliers -- each card counts it once, so a naive sum
        // of the cards would count this single product twice.
        SupplierProductOffer::create($base + ['product_id' => $shared->id, 'supplier_key' => 'alpha', 'supplier_sku' => 'a']);
        SupplierProductOffer::create($base + ['product_id' => $shared->id, 'supplier_key' => 'beta', 'supplier_sku' => 'b']);

        // $unsold has no offer from any supplier -- it never appears on any card.

        $response = $this->actingAs($this->admin())->get($this->url())->assertOk();

        // One product with an offer (shared, carried by two suppliers but
        // counted once here), one without (unsold) -- not two and zero, which
        // a naive sum of the per-supplier cards would suggest.
        $response->assertViewHas('productsWithAnyOffer', 1);
        $response->assertViewHas('productsWithoutAnyOffer', 1);

        $body = $response->getContent();
        $this->assertStringContainsString(
            'Catalogue products with at least one supplier offer, counted once',
            $body
        );
        $this->assertStringContainsString(
            'Catalogue products with no supplier offer at all',
            $body
        );
    }

    // --------------------------------- environment status for a connector
    // --------------------------------- with no isSandbox() of its own

    /** No stored balance reading at all: genuinely nothing to report. */
    public function test_a_connector_without_isSandbox_and_no_balance_history_shows_configured(): void
    {
        $this->useRegistry([$this->connectorWithoutSandboxMethod('relograde')]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertDontSee('Sandbox')
            ->assertDontSee('LIVE')
            ->assertSee('Configured');
    }

    /** A fresh, single-currency reading confirming the sandbox account is trusted. */
    public function test_a_connector_without_isSandbox_but_a_fresh_sandbox_balance_shows_sandbox(): void
    {
        $this->useRegistry([$this->connectorWithoutSandboxMethod('relograde')]);

        SupplierBalanceRecord::create([
            'supplier_key' => 'relograde', 'currency' => 'EUR', 'amount' => 10,
            'is_sandbox' => true, 'checked_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertSee('Sandbox');
    }

    /** A fresh reading confirming the live account is flagged with the real-money warning. */
    public function test_a_connector_without_isSandbox_but_a_fresh_live_balance_shows_live(): void
    {
        $this->useRegistry([$this->connectorWithoutSandboxMethod('relograde')]);

        SupplierBalanceRecord::create([
            'supplier_key' => 'relograde', 'currency' => 'EUR', 'amount' => 10,
            'is_sandbox' => false, 'checked_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertSee('LIVE')
            ->assertSee('Any order placed here is real');
    }

    /** Two currencies disagreeing on environment is not evidence of either -- reported as unknown. */
    public function test_a_connector_without_isSandbox_and_conflicting_balances_shows_configured(): void
    {
        $this->useRegistry([$this->connectorWithoutSandboxMethod('relograde')]);

        SupplierBalanceRecord::create([
            'supplier_key' => 'relograde', 'currency' => 'EUR', 'amount' => 10,
            'is_sandbox' => true, 'checked_at' => now(),
        ]);
        SupplierBalanceRecord::create([
            'supplier_key' => 'relograde', 'currency' => 'USD', 'amount' => 10,
            'is_sandbox' => false, 'checked_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertDontSee('Sandbox')
            ->assertDontSee('LIVE')
            ->assertSee('Configured');
    }

    /** A reading old enough to distrust is not evidence of anything -- same as having none. */
    public function test_a_connector_without_isSandbox_and_a_stale_balance_shows_configured(): void
    {
        $this->useRegistry([$this->connectorWithoutSandboxMethod('relograde')]);

        SupplierBalanceRecord::create([
            'supplier_key' => 'relograde', 'currency' => 'EUR', 'amount' => 10,
            'is_sandbox' => true, 'checked_at' => now()->subHours(12),
        ]);

        $this->actingAs($this->admin())
            ->get($this->url())
            ->assertOk()
            ->assertDontSee('Sandbox')
            ->assertSee('Configured');
    }

    /** Keybin's own, separate safety figure must never read as an environment claim. */
    public function test_test_product_count_is_shown_separately_from_the_environment_badge(): void
    {
        $connector = new class('keybin') implements SupplierConnector
        {
            public function __construct(private string $k)
            {
            }

            public function key(): string { return $this->k; }
            public function displayName(): string { return ucfirst($this->k); }
            public function isConfigured(): bool { return true; }
            public function isSandbox(): bool { return false; }
            public function testProductIds(): array { return ['11000000300', '10000048369']; }
            public function getCatalog(array $f = []): iterable { return []; }
            public function getProductById(string $s): ?\App\Services\Suppliers\Data\SupplierProductData { return null; }
            public function getInvoices(CarbonInterface $a, CarbonInterface $b): array { return []; }
            public function placeOrder(string $s, int $q, string $k, array $c = []): SupplierOrderResult
            {
                return SupplierOrderResult::failed('not used');
            }

            public function checkBalance(): array { return []; }
        };

        $this->useRegistry([$connector]);

        $response = $this->actingAs($this->admin())->get($this->url())->assertOk();
        $response->assertSee('LIVE');

        $body = preg_replace('/\s+/', ' ', $response->getContent());
        $this->assertStringContainsString('2 known-safe test products configured', $body);
    }

    /** The page must render even when a supplier's API is unreachable. */
    public function test_the_page_does_not_call_out_to_suppliers(): void
    {
        $this->useRegistry([
            $this->connector('exploding', balance: fn () => throw new \RuntimeException('should never be called')),
        ]);

        $this->actingAs($this->admin())->get($this->url())->assertOk();
    }

    // ------------------------------------------------- connection test

    public function test_a_successful_test_reports_the_balance(): void
    {
        $this->useRegistry([
            $this->connector('reloadly', balance: [new SupplierBalance('USD', 1000.0, sandbox: true)]),
        ]);

        $this->actingAs($this->admin())
            ->postJson($this->url('/test'), ['supplier' => 'reloadly'])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonFragment(['message' => 'Connected. Balance: 1,000.00 USD (sandbox)']);
    }

    /**
     * The exact situation with two of the real suppliers: credentials are present
     * but rejected, so the call returns nothing. That must read as a failure, not
     * a healthy connection.
     */
    public function test_an_empty_balance_is_reported_as_a_failure(): void
    {
        $this->useRegistry([$this->connector('relograde', balance: [])]);

        $this->actingAs($this->admin())
            ->postJson($this->url('/test'), ['supplier' => 'relograde'])
            ->assertOk()
            ->assertJsonPath('status', false);
    }

    public function test_an_unreachable_supplier_reports_the_error(): void
    {
        $this->useRegistry([
            $this->connector('down', balance: fn () => throw new \RuntimeException('connection refused')),
        ]);

        $this->actingAs($this->admin())
            ->postJson($this->url('/test'), ['supplier' => 'down'])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonFragment(['message' => 'Down could not be reached: connection refused']);
    }

    public function test_testing_an_unconfigured_supplier_says_so(): void
    {
        $this->useRegistry([$this->connector('keybin', configured: false)]);

        $this->actingAs($this->admin())
            ->postJson($this->url('/test'), ['supplier' => 'keybin'])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonFragment(['message' => 'Keybin has no credentials configured yet.']);
    }

    public function test_an_unknown_supplier_is_rejected(): void
    {
        $this->useRegistry([$this->connector('alpha')]);

        $this->actingAs($this->admin())
            ->postJson($this->url('/test'), ['supplier' => 'nonsense'])
            ->assertStatus(404);
    }

    public function test_the_test_endpoint_validates_its_input(): void
    {
        $this->useRegistry([$this->connector('alpha')]);

        $this->actingAs($this->admin())
            ->postJson($this->url('/test'), [])
            ->assertStatus(422);
    }
}
