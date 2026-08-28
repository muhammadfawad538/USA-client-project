<?php

namespace Tests\Support;

use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\Suppliers\SupplierRoutingEngine;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Stand-in suppliers for tests that exercise the order path.
 *
 * Orders route across suppliers now, so a test that wants to observe a purchase has
 * to control what the chosen supplier does rather than mocking one named service.
 * Registering a fake here replaces the whole registry, which is also what stops a
 * test accidentally reaching a real supplier: nothing outside this list can be
 * routed to.
 */
trait FakesSuppliers
{
    /** @var array<string, object> */
    protected array $fakeSuppliers = [];

    /**
     * Register a supplier whose purchase outcome is scripted.
     *
     * @param  callable|Throwable|null  $outcome  what placeOrder does; defaults to succeeding
     */
    protected function fakeSupplier(string $key, $outcome = null, bool $configured = true): object
    {
        $connector = new class($key, $outcome ?? fn () => SupplierOrderResult::success('REF-'.strtoupper($key), ['CODE-1']), $configured) implements SupplierConnector
        {
            public int $orderCalls = 0;

            /** @var array<int, array{sku: string, quantity: int, key: string, context: array}> */
            public array $orders = [];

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

            public function placeOrder(string $sku, int $qty, string $idempotencyKey, array $ctx = []): SupplierOrderResult
            {
                $this->orderCalls++;
                $this->orders[] = ['sku' => $sku, 'quantity' => $qty, 'key' => $idempotencyKey, 'context' => $ctx];

                if ($this->outcome instanceof Throwable) {
                    throw $this->outcome;
                }

                return ($this->outcome)($sku, $qty, $idempotencyKey, $ctx);
            }
        };

        $this->fakeSuppliers[$key] = $connector;

        // Rebuilt rather than mutated, and the routing engine dropped with it, so a
        // supplier registered mid-test is visible to the next request.
        $this->app->instance(SupplierRegistry::class, new SupplierRegistry(array_values($this->fakeSuppliers)));
        $this->app->forgetInstance(SupplierRoutingEngine::class);

        return $connector;
    }

    /** A supplier that answers "no". Nothing was charged, so routing may fall through. */
    protected function fakeRefusingSupplier(string $key, string $why = 'out of stock'): object
    {
        return $this->fakeSupplier($key, fn () => SupplierOrderResult::failed($why));
    }

    /** A supplier that goes quiet. May already have charged, so routing must stop. */
    protected function fakeSilentSupplier(string $key, string $why = 'timed out'): object
    {
        return $this->fakeSupplier($key, fn () => SupplierOrderResult::unknown($why));
    }
}
