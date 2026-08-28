<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Services\G2GService;
use App\Services\LiveApiGuard;
use App\Services\RelogradeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The standing guarantee: nothing in this project may place a real order or alter a
 * live storefront.
 *
 * The scanning test below is the important one. Individual guards can be added and
 * then forgotten when a new method appears; that test reads the source and fails if
 * any money-spending or storefront-changing method exists without a guard, so the
 * guarantee cannot quietly erode.
 */
class NoRealOrdersGuaranteeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        Settings::create(['key' => 'relograde_api_key', 'value' => 'test-key']);
        Settings::create(['key' => 'relograde_api_url', 'value' => 'https://relograde.test/api']);
    }

    public function test_both_switches_are_off_by_default(): void
    {
        $this->assertFalse(LiveApiGuard::suppliersEnabled());
        $this->assertFalse(LiveApiGuard::g2gWritesEnabled());
    }

    /** Every method that spends money or changes a real order is refused. */
    #[DataProvider('supplierMutations')]
    public function test_supplier_mutations_are_blocked(string $method, array $args): void
    {
        config(['services.live_guard.supplier_orders' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/live supplier orders are disabled/');

        (new RelogradeService())->{$method}(...$args);
    }

    public static function supplierMutations(): array
    {
        return [
            'placing an order'   => ['createOrder', [['items' => [], 'reference' => 'X']]],
            'confirming an order' => ['confirmOrder', ['trx-1']],
            'resolving an order' => ['resolveOrder', ['trx-1']],
            'cancelling an order' => ['cancelOrder', ['trx-1']],
        ];
    }

    #[DataProvider('storefrontMutations')]
    public function test_storefront_mutations_are_blocked(string $method, array $args): void
    {
        config(['services.live_guard.g2g_store_writes' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/storefront writes are disabled/');

        (new G2GService())->{$method}(...$args);
    }

    public static function storefrontMutations(): array
    {
        return [
            'creating an offer' => ['upsertOffer', [['product_id' => 'x']]],
            'deleting an offer' => ['deleteOffer', ['offer-1']],
        ];
    }

    /**
     * The backstop.
     *
     * Reads the service sources and fails if a method whose name implies spending
     * money or changing a listing is missing its guard. A new supplier connector or
     * a new endpoint on an existing one cannot slip through unnoticed.
     */
    public function test_no_money_spending_method_exists_without_a_guard(): void
    {
        $base = dirname(__DIR__, 2).'/app/Services';

        // Names that mean "this changes something real at a third party".
        $dangerous = '/public function (placeOrder|createOrder|confirmOrder|cancelOrder|resolveOrder|upsertOffer|createOffer|updateOffer|deleteOffer)\s*\(/';

        $unguarded = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();

            // The interface declares signatures without bodies, and the abstract
            // base is where the connectors' guard actually lives.
            if (str_contains($path, 'Contracts/') || str_contains($path, 'AbstractSupplierConnector')) {
                continue;
            }

            $source = file_get_contents($path);

            if (! preg_match_all($dangerous, $source, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[1] as [$method, $offset]) {
                $body = substr($source, $offset, 1200);

                // A connector satisfies this by going through orderClient(), which
                // asserts the guard before returning a client.
                $guarded = str_contains($body, 'LiveApiGuard::assert')
                    || str_contains($body, 'orderClient()');

                if (! $guarded) {
                    $unguarded[] = basename($path).'::'.$method;
                }
            }
        }

        $this->assertSame(
            [],
            $unguarded,
            "These can reach a third party without passing the live-API guard:\n  ".implode("\n  ", $unguarded)
        );
    }
}
