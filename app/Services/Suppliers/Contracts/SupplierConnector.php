<?php

namespace App\Services\Suppliers\Contracts;

use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Data\SupplierProductData;
use Carbon\CarbonInterface;

/**
 * The contract every supplier integration implements — plan Phase 2a Step 3.
 *
 * The point is that the routing engine, the sync jobs and the fulfilment pipeline
 * can work against any supplier without knowing which one it is. Adding a supplier
 * means writing one class, not touching the pipeline.
 *
 * Implementations must be defensive: return empty results or a failed
 * SupplierOrderResult rather than throwing for ordinary API refusals, since a
 * single unavailable supplier must not stop a sync across the others.
 */
interface SupplierConnector
{
    /** Stable machine key, e.g. "relograde", "zendit". Used in config and storage. */
    public function key(): string;

    /** Human-readable name for dashboards and logs. */
    public function displayName(): string;

    /**
     * Whether credentials are present. False means "not set up yet", and the
     * caller should skip this supplier rather than attempt a call.
     */
    public function isConfigured(): bool;

    /**
     * Fetch the supplier's catalog, already normalized.
     *
     * Filtering (category, product type, merchant quality) must be applied as part
     * of the request wherever the supplier's API supports it, rather than pulled in
     * full and filtered afterwards — several of these catalogs run to tens of
     * thousands of products.
     *
     * @param  array  $filters  connector-specific hints, e.g. ['brand' => 'amazon']
     * @return iterable<SupplierProductData>
     */
    public function getCatalog(array $filters = []): iterable;

    /** One product with its current price and stock, or null if it is gone. */
    public function getProductById(string $supplierSku): ?SupplierProductData;

    /**
     * Buy something. This spends real money.
     *
     * $idempotencyKey must be derived from the originating order so a connector can
     * pass it to suppliers that support idempotent requests. Implementations must
     * never retry this call internally.
     *
     * $context carries data some suppliers require at fulfilment time — notably a
     * customer phone number for telecom top-ups, which cannot be delivered without
     * it.
     */
    public function placeOrder(
        string $supplierSku,
        int $quantity,
        string $idempotencyKey,
        array $context = []
    ): SupplierOrderResult;

    /**
     * Current wallet balances, one entry per currency held.
     *
     * @return array<int, \App\Services\Suppliers\Data\SupplierBalance>
     */
    public function checkBalance(): array;

    /**
     * Invoices issued in a date range.
     *
     * Some suppliers publish invoices days after the order, so callers are expected
     * to re-poll historic ranges rather than assume a range is final.
     *
     * @return array<int, \App\Services\Suppliers\Data\SupplierInvoice>
     */
    public function getInvoices(CarbonInterface $from, CarbonInterface $to): array;
}
