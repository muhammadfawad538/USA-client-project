<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupplierProductOffer;
use App\Models\SyncLog;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * Supplier integrations, made visible.
 *
 * The connectors are otherwise backend-only: there was no way to tell from the
 * dashboard whether a supplier was configured, which environment it pointed at, or
 * whether it could be reached at all. This puts that on a screen, with a
 * connection test that can be run on demand.
 *
 * Deliberately read-only. Nothing here can place an order or change a listing —
 * checking a supplier's health should never be able to spend money.
 */
class SupplierStatusController extends Controller
{
    public function __construct(private readonly SupplierRegistry $registry)
    {
    }

    public function index(): View
    {
        $suppliers = collect($this->registry->all())
            ->map(fn (SupplierConnector $c) => $this->summarise($c))
            ->values();

        return view('admin.suppliers-status.index', [
            'suppliers'    => $suppliers,
            'ordersLocked' => ! (bool) config('services.live_guard.supplier_orders', false),
            'writesLocked' => ! (bool) config('services.live_guard.g2g_store_writes', false),
        ]);
    }

    /**
     * Summarise a supplier without calling out to it.
     *
     * The page must load quickly and must not depend on remote APIs being up, so
     * anything requiring a network call happens only when Test Connection is
     * pressed.
     */
    private function summarise(SupplierConnector $connector): array
    {
        $key = $connector->key();

        $offers = SupplierProductOffer::where('supplier_key', $key);

        $lastSync = SyncLog::where('provider', $key)
            ->where('type', 'catalog_sync')
            ->latest('id')
            ->first();

        return [
            'key'          => $key,
            'name'         => $connector->displayName(),
            'configured'   => $connector->isConfigured(),
            // Not every connector distinguishes environments; those that do expose
            // isSandbox(), and knowing which one you are pointed at matters most
            // for the suppliers whose credentials work against both.
            'sandbox'      => method_exists($connector, 'isSandbox') ? $connector->isSandbox() : null,
            /*
             * Offers and products are different numbers, and this screen showed the
             * first under the second's name. The client spotted it: 14k here against
             * 10k on the products screen. Both are correct — several Keybin merchants
             * list the same game, so one catalogue product carries several offers —
             * so both are now shown rather than one being labelled as the other.
             */
            'offers'       => (clone $offers)->count(),
            'products'     => (clone $offers)->distinct('product_id')->count('product_id'),
            'in_stock'     => (clone $offers)->routable()->count(),
            'paused'       => (clone $offers)->where('is_paused', true)->count(),
            'last_sync'    => $lastSync?->completed_at ?? $lastSync?->created_at,
            'last_status'  => $lastSync?->status,
            'last_message' => $lastSync?->message,
        ];
    }

    /**
     * Reach out to a supplier and report what came back.
     *
     * Uses checkBalance(), which every connector implements and which changes
     * nothing at the supplier — it exercises credentials, network and response
     * parsing in one call without any risk.
     */
    public function test(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier' => ['required', 'string', 'max:32'],
        ]);

        $key = $validated['supplier'];

        if (! $this->registry->has($key)) {
            return response()->json([
                'status'  => false,
                'message' => 'No connector is registered for "'.$key.'".',
            ], 404);
        }

        $connector = $this->registry->get($key);

        if (! $connector->isConfigured()) {
            return response()->json([
                'status'  => false,
                'message' => $connector->displayName().' has no credentials configured yet.',
            ]);
        }

        try {
            $balances = $connector->checkBalance();
        } catch (Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => $connector->displayName().' could not be reached: '.$e->getMessage(),
            ]);
        }

        if (empty($balances)) {
            return response()->json([
                'status'  => false,
                'message' => $connector->displayName().' responded, but returned no balance. '
                    .'That usually means the credentials are rejected or point at the wrong environment.',
            ]);
        }

        $summary = collect($balances)
            ->map(fn ($b) => number_format($b->amount, 2).' '.$b->currency.($b->sandbox ? ' (sandbox)' : ''))
            ->implode(', ');

        return response()->json([
            'status'  => true,
            'message' => 'Connected. Balance: '.$summary,
        ]);
    }
}
