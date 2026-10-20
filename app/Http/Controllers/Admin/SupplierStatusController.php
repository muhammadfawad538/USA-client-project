<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\SupplierBalanceRecord;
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
            /*
             * The catalogue-wide figures that actually explain why summing the
             * per-supplier "Products" cards below never equals the Catalogue
             * Products figure on the dashboard: a product carried by more than
             * one supplier is counted once per card (inflating a naive sum),
             * while a product with no supplier offer at all never appears on
             * any card (deflating it) -- the two effects pull in opposite
             * directions and do not cancel out, so neither total should be
             * "corrected" to match the other; they measure different things.
             */
            'productsWithAnyOffer'    => Product::whereHas('supplierOffers')->count(),
            'productsWithoutAnyOffer' => Product::whereDoesntHave('supplierOffers')->count(),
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
            'sandbox'      => $this->resolveSandboxState($connector),
            // A connector-level signal for "will a real order through this
            // supplier land on a known, wallet-safe SKU" -- entirely separate
            // from the environment badge above. Never folded into "sandbox",
            // since a connector can have no sandbox at all and still offer
            // this (Keybin's exact shape).
            'testProductCount' => method_exists($connector, 'testProductIds')
                ? count($connector->testProductIds())
                : null,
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
     * Whether this connector is pointed at a sandbox, a live environment, or
     * neither can be reliably said -- true/false/null, rendered on screen as
     * Sandbox/LIVE/"Configured".
     *
     * Most connectors expose isSandbox() themselves, derived from something
     * that actually distinguishes the environment (a key prefix, a base URL).
     * A connector with no such distinction to make (Relograde: one documented
     * host, no separate sandbox) has nothing to report here on its own -- but
     * its own wallet API states which account state a balance came from, and
     * that is already captured, without any extra network call, by the hourly
     * suppliers:check-balances job into supplier_balances. Reusing that here
     * is "verified account environment," not a guess: only trusted when every
     * currency on record agrees and the reading is still fresh, since a stale
     * or conflicting one is not evidence of anything.
     */
    private function resolveSandboxState(SupplierConnector $connector): ?bool
    {
        if (method_exists($connector, 'isSandbox')) {
            return $connector->isSandbox();
        }

        $records = SupplierBalanceRecord::forSupplier($connector->key())->get();

        if ($records->isEmpty() || $records->contains(fn (SupplierBalanceRecord $r) => $r->isStale())) {
            return null;
        }

        $states = $records->pluck('is_sandbox')->unique();

        return $states->count() === 1 ? $states->first() : null;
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

    /**
     * Words that mean a field's VALUE must never reach this screen, wherever
     * it appears in the payload (substring match, case-insensitive, checked
     * against the key name).
     *
     * Not a theoretical worry: Relograde's and Keybin's getInvoices() each
     * pass their FULL order object through as raw (confirmed by reading
     * their own code) -- the exact same object each connector's own
     * extractDeliveries() mines for a delivered code/PIN/redemption link
     * (Relograde's own docblock on that method: "Deliveries are returned to
     * the caller but never logged"). A diagnostic meant to be run against a
     * real staging account must honour that same rule, not just the ones a
     * connector happens to label as a credential.
     */
    private const REDACT_VALUE_IF_KEY_CONTAINS = [
        'code', 'pin', 'serial', 'key', 'secret', 'token', 'password',
        'url', 'link', 'email', 'phone', 'card', 'cvv', 'redemption',
        'iban', 'account_number', 'ssn',
    ];

    /**
     * Read a connector's own recent invoice/transaction feed and show exactly
     * what it contains -- the safe, admin-triggered way to answer "does this
     * supplier's response actually distinguish a wallet top-up from an
     * ordinary purchase," without this codebase ever guessing a field name
     * or value it has not independently confirmed.
     *
     * getInvoices() is confirmed read-only on every connector (each one's own
     * class docblock states its invoice endpoint is a GET; there is no order
     * or write path reachable from here) -- the same guarantee test() above
     * already relies on for checkBalance(). A 7-day window matches
     * suppliers:pull-invoices's own default lookback, so what this shows is
     * exactly what the real scheduled pull would see.
     *
     * The raw payload is redacted, recursively, before it ever leaves this
     * method -- see redactSensitive()'s own docblock for why "financial
     * record" is not the same claim as "safe to display."
     */
    public function inspectInvoices(Request $request): JsonResponse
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
            $invoices = $connector->getInvoices(now()->subDays(7), now());
        } catch (Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => $connector->displayName().' could not be read: '.$e->getMessage(),
            ]);
        }

        if (empty($invoices)) {
            return response()->json([
                'status'  => true,
                'count'   => 0,
                'message' => 'No transactions in the last 7 days to inspect.',
            ]);
        }

        // Every top-level key seen across every raw payload, not a guess at
        // which one (if any) marks a credit/top-up -- that is for whoever
        // reads this response to confirm by eye against the actual values.
        $fieldsSeen = collect($invoices)
            ->flatMap(fn ($invoice) => array_keys($invoice->raw))
            ->unique()
            ->sort()
            ->values();

        return response()->json([
            'status'      => true,
            'count'       => count($invoices),
            'message'     => sprintf(
                '%d transaction(s) found. Review the field names and redacted sample below to confirm '.
                'whether (and how) this feed distinguishes a wallet top-up from an ordinary purchase. '.
                'Values that look like a code, PIN, link, or other sensitive field are shown as [redacted], '.
                'never the real value.',
                count($invoices)
            ),
            'fields_seen' => $fieldsSeen,
            'sample'      => collect($invoices)
                ->take(5)
                ->map(fn ($invoice) => $this->redactSensitive($invoice->raw))
                ->values(),
        ]);
    }

    /**
     * Recursively replace the VALUE of any LEAF key that looks sensitive with
     * a fixed placeholder -- the key name itself is kept (that is the whole
     * point: a human needs to see that a "pin" or "code" field exists
     * structurally, just never its actual value), and every other field is
     * left exactly as the connector returned it.
     *
     * A container key is never redacted wholesale just because its own name
     * also matches -- "codes" (an array of entries) must still be walked
     * into, so the "code"/"pin" string one level down gets caught; checked
     * confirmed live by this method's own test, which failed the first time
     * exactly this way, with "codes" itself being replaced outright and the
     * real values underneath never reached at all.
     *
     * Deliberately broad and substring-based rather than an exact, narrow
     * list: over-redacting a harmless field costs nothing here, since this
     * screen's job is to reveal a transaction-TYPE field, never a code,
     * link, or PIN -- under-redacting one of those costs real money.
     */
    private function redactSensitive(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            $redacted = [];

            foreach ($value as $field => $fieldValue) {
                $redacted[$field] = $this->redactSensitive($fieldValue, is_string($field) ? $field : null);
            }

            return $redacted;
        }

        if ($key !== null && $this->keyLooksSensitive($key)) {
            return '[redacted]';
        }

        return $value;
    }

    private function keyLooksSensitive(string $key): bool
    {
        $key = strtolower($key);

        foreach (self::REDACT_VALUE_IF_KEY_CONTAINS as $term) {
            if (str_contains($key, $term)) {
                return true;
            }
        }

        return false;
    }
}
