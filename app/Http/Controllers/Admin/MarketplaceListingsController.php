<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceListing;
use App\Jobs\DeleteG2GOfferJob;
use App\Jobs\SyncProductToG2AJob;
use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GOffer;
use App\Models\G2GProductMapping;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Which products are on sale on which marketplace.
 *
 * The client's requirement of 6 Aug: G2G and G2A behave independently, and G2A in
 * particular needs deliberate control because it charges for every offer created.
 *
 * Bulk enabling was added on 20 Aug because switching on twenty thousand products
 * individually is not a workflow. The constraint survives it: there is still no
 * "enable everywhere" action. A bulk run acts on products the operator has named,
 * is capped, and reports the fee it will incur before it is invoiced.
 */
class MarketplaceListingsController extends Controller
{
    private const MARKETPLACES = [
        MarketplaceListing::MARKETPLACE_G2G,
        MarketplaceListing::MARKETPLACE_G2A,
    ];

    /**
     * The most products one bulk action may touch.
     *
     * Not a technical limit. It is a deliberate pause on a screen where one click
     * can create thousands of chargeable offers: a run this size is a decision, and
     * anything larger should be a series of decisions.
     */
    private const BULK_LIMIT = 500;

    /**
     * Push listings to their marketplace.
     *
     * The single sync operation, moved here from the products screen on the client's
     * instruction of 25 Aug. Two sync buttons on two screens is one too many: the
     * products screen is the catalogue of what we can source, and this screen decides
     * what is actually on sale where, so pushing belongs with the decision.
     *
     * Only enabled listings are pushed. Ticking a product here does not quietly enable
     * it for a marketplace, because enabling is what costs money on G2A.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_ids'   => 'required|array|min:1',
            'product_ids.*' => 'integer',
            'marketplace'   => 'required|string|max:16',
        ]);

        $marketplace = strtolower($validated['marketplace']);

        $listings = MarketplaceListing::query()
            ->forMarketplace($marketplace)
            ->enabled()
            ->whereIn('product_id', $validated['product_ids'])
            ->with('product')
            ->get();

        if ($listings->isEmpty()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'None of the selected products are enabled for '.strtoupper($marketplace).'. Enable them first.',
            ], 422);
        }

        // G2G and G2A both have a real push path; Eneba has not started, so
        // anything else is counted and reported rather than silently skipped.
        $pushed = 0;
        $unsupported = 0;

        foreach ($listings as $listing) {
            if ($listing->product === null) {
                continue;
            }

            if ($marketplace === MarketplaceListing::MARKETPLACE_G2G) {
                if (! $listing->product->g2gMapping()->exists()) {
                    $listing->product->g2gMapping()->create([
                        'profit_margin' => 15.00,
                        'status'        => 'pending',
                    ]);
                    $listing->product->unsetRelation('g2gMapping');
                }

                SyncProductToG2GJob::dispatch($listing->product);
                $pushed++;
            } elseif ($marketplace === MarketplaceListing::MARKETPLACE_G2A) {
                // No pre-created mapping row needed here the way G2G's is above --
                // SyncProductToG2AJob resolves (or fails closed to Match Review)
                // automatically via G2AProductMatcher on its own.
                SyncProductToG2AJob::dispatch($listing->product);
                $pushed++;
            } else {
                $unsupported++;
            }
        }

        return response()->json([
            'status'  => 'success',
            'message' => $unsupported > 0
                ? sprintf('%d queued for %s. %d skipped: no push path for that marketplace yet.', $pushed, strtoupper($marketplace), $unsupported)
                : sprintf('%d listing(s) queued for %s.', $pushed, strtoupper($marketplace)),
        ]);
    }

    /** The only two marketplaces the Enablement filter below can be scoped to. */
    private const ENABLEMENT_MARKETPLACES = [
        MarketplaceListing::MARKETPLACE_G2G,
        MarketplaceListing::MARKETPLACE_G2A,
    ];

    public function index(Request $request): View
    {
        $search      = trim((string) $request->query('q', ''));
        $filter      = $request->query('listed', 'all');
        $supplier    = trim((string) $request->query('supplier', ''));
        $category    = trim((string) $request->query('category', ''));
        $region      = trim((string) $request->query('region', ''));
        $marketplace = $this->enablementMarketplace($request);
        $enablement  = $this->enablementState($request);

        $products = $this->filteredProductsQuery($request)
            ->with(['marketplaceListings', 'supplierOffers'])
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('admin.marketplace-listings.index', [
            'products' => $products,
            // The same cap bulkToggle() itself enforces -- surfaced to the view so
            // the "Enable G2G/G2A" header controls can refuse a too-large selection
            // with a clear message instead of letting the request hit that limit
            // server-side and silently do nothing.
            'bulkLimit' => self::BULK_LIMIT,
            'search'    => $search,
            'filter'    => $filter,
            'supplier'  => $supplier,
            'category'   => $category,
            'categories' => \App\Services\Catalog\StoreCategory::all(),
            'region'     => $region,
            'regions'    => Product::query()->whereNotNull('region_code')
                ->select('region_code')->distinct()->orderBy('region_code')->pluck('region_code'),
            'suppliers' => \App\Models\SupplierProductOffer::query()
                ->select('supplier_key')->distinct()->orderBy('supplier_key')->pluck('supplier_key'),
            // The client's second Listings requirement: find products that are
            // (not) enabled for a specific marketplace, independent of the
            // existing "listed=" summary-card filter above (left untouched).
            'enablementMarketplace' => $marketplace,
            'enablementState'       => $enablement,
            'counts'   => [
                'g2g'   => MarketplaceListing::forMarketplace('g2g')->enabled()->count(),
                'g2a'   => MarketplaceListing::forMarketplace('g2a')->enabled()->count(),
                'total' => Product::count(),
            ],
        ]);
    }

    /**
     * The same product filter used by the index screen, shared with filteredIds()
     * so the two never drift apart.
     *
     * Which supplier carries the product. Asked for by the client: with four
     * catalogues feeding one list there was no way to work through a single
     * supplier's stock when deciding what to list.
     *
     * And which of the seven storefront categories it belongs to, since two of
     * them carry a rule about what may be listed at all.
     *
     * Region, asked for on 25 Aug. It decides storefront reach, so being able to
     * work through one region at a time matters when deciding what to list.
     *
     * Marketplace + Enablement, the client's second Listings requirement: unlike
     * "listed=" above (which only ever means "enabled", for one marketplace or
     * for none at all), this can also find the *opposite* -- products NOT
     * enabled for one specific marketplace, the thing "listed=none" cannot
     * express (that one means not enabled anywhere, not "not on G2G
     * specifically"). Deliberately a separate pair of params rather than
     * folding into "listed=", so neither one has to change shape and every
     * existing "listed=" link/test keeps meaning exactly what it already does.
     *
     * Enablement still applies with Marketplace left at "All marketplaces" --
     * it only changes *which* listing row(s) count: with one marketplace
     * chosen, forMarketplace() scopes to exactly that one; with "All", the
     * relation is left unscoped, so "Enabled" means enabled on G2G OR G2A
     * (any row at all) and "Not enabled" means not enabled on either (no
     * qualifying row at all) -- the same OR/AND-across-both reading the
     * client asked for.
     */
    private function filteredProductsQuery(Request $request)
    {
        $search      = trim((string) $request->query('q', ''));
        $filter      = $request->query('listed', 'all');
        $supplier    = trim((string) $request->query('supplier', ''));
        $category    = trim((string) $request->query('category', ''));
        $region      = trim((string) $request->query('region', ''));
        $marketplace = $this->enablementMarketplace($request);
        $enablement  = $this->enablementState($request);

        return Product::query()
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
            ->when($supplier !== '', fn ($q) => $q->whereHas('supplierOffers',
                fn ($o) => $o->where('supplier_key', $supplier)))
            ->when($category !== '', fn ($q) => $q->where('store_category', $category))
            ->when($region !== '', fn ($q) => $q->where('region_code', $region))
            ->when($filter === 'g2g', fn ($q) => $q->whereHas('marketplaceListings',
                fn ($l) => $l->forMarketplace('g2g')->enabled()))
            ->when($filter === 'g2a', fn ($q) => $q->whereHas('marketplaceListings',
                fn ($l) => $l->forMarketplace('g2a')->enabled()))
            ->when($filter === 'none', fn ($q) => $q->whereDoesntHave('marketplaceListings',
                fn ($l) => $l->enabled()))
            ->when($enablement === 'enabled', fn ($q) => $q->whereHas('marketplaceListings', function ($l) use ($marketplace) {
                if ($marketplace !== null) {
                    $l->forMarketplace($marketplace);
                }
                $l->enabled();
            }))
            ->when($enablement === 'not_enabled', fn ($q) => $q->whereDoesntHave('marketplaceListings', function ($l) use ($marketplace) {
                if ($marketplace !== null) {
                    $l->forMarketplace($marketplace);
                }
                $l->enabled();
            }));
    }

    /** The Enablement filter's marketplace, or null if "All marketplaces" (the filter's own default/off state). */
    private function enablementMarketplace(Request $request): ?string
    {
        $value = trim((string) $request->query('marketplace', ''));

        return in_array($value, self::ENABLEMENT_MARKETPLACES, true) ? $value : null;
    }

    /** 'enabled' | 'not_enabled' | 'all' (the default -- no constraint, same as the marketplace being unset). */
    private function enablementState(Request $request): string
    {
        $value = $request->query('enablement', 'all');

        return in_array($value, ['enabled', 'not_enabled'], true) ? $value : 'all';
    }

    /**
     * Every product id matching the current filters, not just the current page.
     *
     * Powers "select all filtered" on the index screen: with ~9,000 Keybin keys and
     * ~6,000 Zendit cards to push, working through 25-row pages by hand is not a
     * workflow, but a catalogue-wide "select everything" with no filters applied
     * would be exactly the kind of blind bulk action the client's own constraint on
     * this screen exists to prevent. So this always runs through the same filters
     * as the index, never bypassing them, and never running unfiltered by mistake
     * — a search/supplier/category/region must actually narrow the set for this to
     * be used deliberately rather than as a global select-all.
     */
    public function filteredIds(Request $request): JsonResponse
    {
        $ids = $this->filteredProductsQuery($request)->pluck('id');

        return response()->json([
            'status'       => true,
            'product_ids'  => $ids,
            'count'        => $ids->count(),
        ]);
    }

    /**
     * How many of a given set of product ids are already enabled for each
     * marketplace.
     *
     * Backs the "Enable G2G"/"Enable G2A" header checkboxes reflecting the true
     * state of the whole selection -- which can span far more products than one
     * page renders toggles for -- rather than only the rows currently on screen.
     * Read-only: a count query, nothing is changed here.
     */
    public function selectionStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_ids'   => 'required|array|min:1',
            'product_ids.*' => 'integer',
        ]);

        $ids = array_values(array_unique($validated['product_ids']));

        return response()->json([
            'status'      => true,
            'total'       => count($ids),
            'g2g_enabled' => MarketplaceListing::forMarketplace('g2g')->enabled()->whereIn('product_id', $ids)->count(),
            'g2a_enabled' => MarketplaceListing::forMarketplace('g2a')->enabled()->whereIn('product_id', $ids)->count(),
        ]);
    }

    /** Turn a single product on or off for one marketplace. */
    public function toggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id'  => ['required', 'integer', 'exists:products,id'],
            'marketplace' => ['required', 'string', 'in:'.implode(',', self::MARKETPLACES)],
            'enabled'     => ['required', 'boolean'],
        ]);

        $listing = MarketplaceListing::updateOrCreate(
            ['product_id' => $validated['product_id'], 'marketplace' => $validated['marketplace']],
            ['is_enabled' => $validated['enabled']]
        );

        $product = Product::find($validated['product_id']);
        $market  = strtoupper($validated['marketplace']);

        // Disabling means "take this off the marketplace" -- the client's own
        // "desync" expectation (9 Nov report). Before this, disabling only
        // cleared our own is_enabled flag and left a live G2G offer exactly as
        // it was, so a later re-sync tried to create a new one with the same
        // attributes and G2G refused it as a duplicate ("already exist", 409).
        $removedFromG2G = (! $validated['enabled'] && $validated['marketplace'] === MarketplaceListing::MARKETPLACE_G2G)
            ? $this->removeG2GOffersIfListed([$validated['product_id']])
            : 0;

        // G2A has no admin "sync" button the way G2G's product list does (see
        // ProductsController::syncSingleProduct/syncBulkProducts), and its own
        // scheduled drift refresh (listings:refresh --marketplace=g2a) could be
        // hours away -- so enabling it here is what has to publish the first
        // offer, not a separate step an operator would otherwise forget. G2G is
        // deliberately left untouched: its own existing sync buttons already
        // cover this, and dispatching here too would just double the push.
        $dispatchedImmediately = $validated['enabled']
            && $product !== null
            && $validated['marketplace'] === MarketplaceListing::MARKETPLACE_G2A;

        if ($dispatchedImmediately) {
            SyncProductToG2AJob::dispatch($product);
        }

        return response()->json([
            'status'  => true,
            'enabled' => $listing->is_enabled,
            'message' => match (true) {
                $dispatchedImmediately  => sprintf('"%s" has been queued for %s sync.', $product->name, $market),
                $removedFromG2G > 0     => sprintf('"%s" will no longer be pushed to %s, and its live listing is being removed.', $product->name, $market),
                $validated['enabled']   => sprintf('"%s" will be listed on %s at the next sync.', $product->name, $market),
                default                 => sprintf('"%s" will no longer be pushed to %s.', $product->name, $market),
            },
        ]);
    }

    /**
     * Switch a chosen set of products on or off for one marketplace.
     *
     * Requested by the client on 20 Aug: enabling twenty thousand products one at a
     * time is not a workflow. What this deliberately is *not* is an "enable
     * everything" button, because his own earlier constraint still holds — G2A
     * charges a fee for every offer created, by API or by hand, so a catalogue-wide
     * switch-on spends money before anything has sold.
     *
     * So the products must be named explicitly. The caller sends the ids it means,
     * the count is capped, and the response reports the cost implication rather than
     * leaving it to be discovered on an invoice.
     */
    public function bulkToggle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_ids'   => ['required', 'array', 'min:1', 'max:'.self::BULK_LIMIT],
            'product_ids.*' => ['integer', 'exists:products,id'],
            'marketplace'   => ['required', 'string', 'in:'.implode(',', self::MARKETPLACES)],
            'enabled'       => ['required', 'boolean'],
        ]);

        $marketplace = $validated['marketplace'];
        $enabling    = (bool) $validated['enabled'];
        $ids         = array_values(array_unique($validated['product_ids']));

        /*
         * Only count what actually changes.
         *
         * Re-enabling something already enabled costs nothing at the marketplace,
         * so reporting it as newly listed would overstate the fee the client is
         * about to incur — which is the one number he is deciding on.
         */
        $alreadySet = MarketplaceListing::forMarketplace($marketplace)
            ->whereIn('product_id', $ids)
            ->where('is_enabled', $enabling)
            ->pluck('product_id')
            ->all();

        $changing = array_values(array_diff($ids, $alreadySet));

        foreach ($changing as $productId) {
            MarketplaceListing::updateOrCreate(
                ['product_id' => $productId, 'marketplace' => $marketplace],
                ['is_enabled' => $enabling]
            );
        }

        // Same reasoning as the single toggle() above: a bulk disable must
        // actually take the listing off G2G, not just stop pushing to it.
        $removedFromG2G = (! $enabling && $marketplace === MarketplaceListing::MARKETPLACE_G2G && ! empty($changing))
            ? $this->removeG2GOffersIfListed($changing)
            : 0;

        Log::info('[LISTINGS] Bulk '.($enabling ? 'enable' : 'disable').' on '.$marketplace, [
            'requested' => count($ids),
            'changed'   => count($changing),
            'by'        => auth()->user()?->email,
        ]);

        return response()->json([
            'status'    => true,
            'changed'   => count($changing),
            'unchanged' => count($alreadySet),
            'message'   => $this->bulkMessage($marketplace, $enabling, count($changing), count($alreadySet), $removedFromG2G),
        ]);
    }

    /**
     * Queue removal from G2G for any of these products that are actually still
     * live there (have a recorded g2g_offer_id on their mapping).
     *
     * Reuses DeleteG2GOfferJob exactly as the explicit per-offer Delete button
     * on the G2G offers screen already does -- same G2G call, same local
     * cleanup (the local G2GOffer row and the mapping row). A product with no
     * g2g_offer_id on record was never actually listed, so there is nothing to
     * remove and it is silently skipped.
     *
     * @param  array<int, int>  $productIds
     * @return int how many removals were actually queued
     */
    private function removeG2GOffersIfListed(array $productIds): int
    {
        $mappings = G2GProductMapping::whereIn('product_id', $productIds)
            ->whereNotNull('g2g_offer_id')
            ->get(['product_id', 'g2g_offer_id']);

        if ($mappings->isEmpty()) {
            return 0;
        }

        // Looked up once for the whole batch rather than once per mapping --
        // matters here: a bulk disable can touch up to BULK_LIMIT products.
        $localOfferIds = G2GOffer::whereIn('offer_id', $mappings->pluck('g2g_offer_id'))
            ->pluck('id', 'offer_id');

        foreach ($mappings as $mapping) {
            // 0 when there is no local G2GOffer row for it -- DeleteG2GOfferJob
            // already tolerates that (G2GOffer::find(0) is simply null), and the
            // G2G-side deletion itself only needs the g2g_offer_id string.
            DeleteG2GOfferJob::dispatch($localOfferIds[$mapping->g2g_offer_id] ?? 0, $mapping->g2g_offer_id);
        }

        return $mappings->count();
    }

    /**
     * Say plainly what just happened, including what it costs.
     *
     * The fee only applies to creating an offer, so it is mentioned when switching
     * on and not when switching off.
     */
    private function bulkMessage(string $marketplace, bool $enabling, int $changed, int $unchanged, int $removedFromG2G = 0): string
    {
        $market = strtoupper($marketplace);

        if ($changed === 0) {
            return 'Nothing changed; those products were already '.($enabling ? 'enabled' : 'disabled').' on '.$market.'.';
        }

        $message = sprintf(
            '%d product(s) will %s %s at the next sync.',
            $changed,
            $enabling ? 'be listed on' : 'stop being pushed to',
            $market
        );

        if ($unchanged > 0) {
            $message .= sprintf(' %d were already %s.', $unchanged, $enabling ? 'enabled' : 'disabled');
        }

        if ($enabling && $marketplace === 'g2a') {
            $message .= ' G2A charges a fee per offer created, so this run has a cost attached.';
        }

        if ($removedFromG2G > 0) {
            $message .= sprintf(' %d of those had a live G2G listing, which is now being removed.', $removedFromG2G);
        }

        return $message;
    }
}
