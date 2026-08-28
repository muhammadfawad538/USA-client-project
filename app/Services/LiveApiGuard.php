<?php

namespace App\Services;

use RuntimeException;

/**
 * Kill switch for calls that touch the real world.
 *
 * The local environment now carries working G2G and Relograde credentials, which
 * means a stray sync button, a queue worker, or a replayed webhook could spend real
 * money or alter the live G2G storefront. Development is supposed to be safe by
 * default, so those calls are blocked here unless deliberately switched on.
 *
 * Two separate switches, because the risks differ:
 *
 *   SUPPLIER_LIVE_ORDERS_ENABLED  spends money at a supplier
 *   G2G_LIVE_STORE_WRITES_ENABLED changes listings customers can buy
 *
 * The plan's constraint "live G2G system must not be disturbed" is the second one.
 */
class LiveApiGuard
{
    public static function suppliersEnabled(): bool
    {
        return (bool) config('services.live_guard.supplier_orders', false);
    }

    public static function g2gWritesEnabled(): bool
    {
        return (bool) config('services.live_guard.g2g_store_writes', false);
    }

    /**
     * Throw unless real supplier purchases are switched on.
     */
    public static function assertSupplierOrdersAllowed(string $supplier): void
    {
        if (self::suppliersEnabled()) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Blocked a real %s purchase: live supplier orders are disabled in this environment (%s). '
            .'Set SUPPLIER_LIVE_ORDERS_ENABLED=true only when you intend to spend real money.',
            $supplier,
            config('app.env')
        ));
    }

    public static function g2aWritesEnabled(): bool
    {
        return (bool) config('services.live_guard.g2a_store_writes', false);
    }

    /**
     * Throw unless writes to the live G2A storefront are switched on.
     *
     * Separate from the G2G switch on purpose. The two marketplaces are independent,
     * and G2A charges for every offer created, so enabling one must never imply the
     * other. The same credentials work against G2A's sandbox and live hosts, which
     * makes this the second line of defence behind the base URL.
     */
    public static function assertG2AStoreWritesAllowed(string $operation): void
    {
        if (self::g2aWritesEnabled()) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Blocked a live G2A store write (%s): G2A writes are disabled in this environment (%s). '
            .'G2A charges per offer created, so set G2A_LIVE_STORE_WRITES_ENABLED=true only when you intend that.',
            $operation,
            config('app.env')
        ));
    }

    /**
     * Throw unless writes to the live G2G storefront are switched on.
     */
    public static function assertG2GStoreWritesAllowed(string $operation): void
    {
        if (self::g2gWritesEnabled()) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Blocked a live G2G store write (%s): storefront writes are disabled in this environment (%s). '
            .'Set G2G_LIVE_STORE_WRITES_ENABLED=true only when you intend to change real listings.',
            $operation,
            config('app.env')
        ));
    }
}
