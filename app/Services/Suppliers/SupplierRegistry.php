<?php

namespace App\Services\Suppliers;

use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Exceptions\SupplierException;

/**
 * Where the system looks up supplier connectors.
 *
 * Callers ask for suppliers by capability — "all the ones that are actually
 * configured" — rather than naming classes, so adding an integration is a matter
 * of registering it here and nothing downstream changes.
 */
class SupplierRegistry
{
    /** @var array<string, SupplierConnector> */
    private array $connectors = [];

    /**
     * @param  iterable<SupplierConnector>  $connectors
     */
    public function __construct(iterable $connectors = [])
    {
        foreach ($connectors as $connector) {
            $this->register($connector);
        }
    }

    public function register(SupplierConnector $connector): void
    {
        $this->connectors[$connector->key()] = $connector;
    }

    public function has(string $key): bool
    {
        return isset($this->connectors[$key]);
    }

    public function get(string $key): SupplierConnector
    {
        if (! $this->has($key)) {
            throw new SupplierException(
                sprintf('Unknown supplier "%s". Registered: %s', $key, implode(', ', $this->keys()) ?: 'none'),
                $key
            );
        }

        return $this->connectors[$key];
    }

    /** @return array<int, string> */
    public function keys(): array
    {
        return array_keys($this->connectors);
    }

    /** @return array<string, SupplierConnector> */
    public function all(): array
    {
        return $this->connectors;
    }

    /**
     * Only the suppliers whose credentials are present.
     *
     * This is what sync and routing should iterate: an unconfigured supplier is
     * skipped silently rather than throwing partway through a run.
     *
     * @return array<string, SupplierConnector>
     */
    public function configured(): array
    {
        return array_filter($this->connectors, fn (SupplierConnector $c) => $c->isConfigured());
    }
}
