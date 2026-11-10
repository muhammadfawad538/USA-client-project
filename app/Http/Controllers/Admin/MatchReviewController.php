<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SyncProductToG2AJob;
use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceMatchReview;
use App\Models\MarketplaceOrder;
use App\Models\G2AProduct;
use App\Models\G2GProduct;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * Review queue for products the matcher would not guess at.
 *
 * Completes the plan's Phase 2a Step 1 requirements to "build a manual override
 * mapping table in the admin dashboard for products that cannot be auto-matched"
 * and to "log all unmatched products clearly so they can be reviewed".
 *
 * The matcher deliberately refuses low-confidence matches instead of publishing a
 * guess, so this screen is where those land.
 */
class MatchReviewController extends Controller
{
    public function index(Request $request): View
    {
        $status      = $request->query('status', MarketplaceMatchReview::STATUS_PENDING);
        $marketplace = $request->query('marketplace', MarketplaceOrder::MARKETPLACE_G2G);

        // Free text against the two fields an operator actually thinks in: the
        // product's own name, and the brand the matcher parsed out of it.
        $search = trim((string) $request->query('q', ''));

        // Exact-match dropdowns rather than more LIKE search: both are small,
        // already-parsed values, so a picklist is faster to use than typing.
        $brand  = trim((string) $request->query('brand', ''));
        $region = trim((string) $request->query('region', ''));

        // A review has no supplier column of its own -- a supplier is a fact about
        // the product it's reviewing, read off supplier_product_offers. Filtering
        // this way needs no supplier-specific code at all: any connector already
        // registered in SupplierRegistry (see supplierFilterOptions() below) works
        // here automatically the moment it has an offer on a reviewed product.
        $supplier = trim((string) $request->query('supplier', ''));

        $reviews = MarketplaceMatchReview::with('product')
            ->when($marketplace !== 'all', fn ($q) => $q->forMarketplace($marketplace))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('product_name', 'like', '%'.$search.'%')
                ->orWhere('parsed_brand', 'like', '%'.$search.'%')))
            ->when($brand !== '', fn ($q) => $q->where('parsed_brand', $brand))
            ->when($region !== '', fn ($q) => $q->where('parsed_region', $region))
            ->when($supplier !== '', fn ($q) => $q->whereHas(
                'product.supplierOffers',
                fn ($sub) => $sub->where('supplier_key', $supplier)
            ))
            ->when($marketplace !== 'all', fn ($q) => $q->forActiveProduct($marketplace))
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return view('admin.match-reviews.index', [
            'reviews'        => $reviews,
            'status'         => $status,
            'marketplace'    => $marketplace,
            'marketplaces'   => ['all' => 'All marketplaces', 'g2g' => 'G2G', 'g2a' => 'G2A'],
            'search'         => $search,
            'brand'          => $brand,
            'region'         => $region,
            'supplier'       => $supplier,
            'suppliers'      => $this->supplierFilterOptions($marketplace),
            'brands'         => MarketplaceMatchReview::query()
                ->when($marketplace !== 'all', fn ($q) => $q->forMarketplace($marketplace))
                ->whereNotNull('parsed_brand')->where('parsed_brand', '!=', '')
                ->select('parsed_brand')->distinct()->orderBy('parsed_brand')->pluck('parsed_brand'),
            'regions'        => MarketplaceMatchReview::query()
                ->when($marketplace !== 'all', fn ($q) => $q->forMarketplace($marketplace))
                ->whereNotNull('parsed_region')->where('parsed_region', '!=', '')
                ->select('parsed_region')->distinct()->orderBy('parsed_region')->pluck('parsed_region'),
            'pendingCount'   => MarketplaceMatchReview::query()
                ->when($marketplace !== 'all', fn ($q) => $q->forMarketplace($marketplace))
                ->where('status', MarketplaceMatchReview::STATUS_PENDING)
                ->when($marketplace !== 'all', fn ($q) => $q->forActiveProduct($marketplace))
                ->count(),
            'resolvedCount'  => MarketplaceMatchReview::query()
                ->when($marketplace !== 'all', fn ($q) => $q->forMarketplace($marketplace))
                ->where('status', MarketplaceMatchReview::STATUS_RESOLVED)
                ->when($marketplace !== 'all', fn ($q) => $q->forActiveProduct($marketplace))
                ->count(),
            'overrideCount'  => MarketplaceProductOverride::query()
                ->when($marketplace !== 'all', fn ($q) => $q->forMarketplace($marketplace))
                ->count(),
        ]);
    }

    /**
     * Supplier dropdown options: every supplier_key that actually backs a
     * currently-reviewed product, scoped the same way the brand/region
     * dropdowns above are.
     *
     * Reads directly off supplier_product_offers rather than a hardcoded list, so
     * a supplier added later (a new SupplierConnector, per SupplierRegistry's own
     * docblock: "adding an integration is a matter of registering it here and
     * nothing downstream changes") appears in this filter the moment it has an
     * offer on a reviewed product -- nothing here needs to change for that.
     *
     * @return Collection<string, string> supplier_key => display name
     */
    private function supplierFilterOptions(string $marketplace): Collection
    {
        $registry = app(SupplierRegistry::class);

        $keys = SupplierProductOffer::query()
            ->whereIn('product_id', MarketplaceMatchReview::query()
                ->when($marketplace !== 'all', fn ($q) => $q->forMarketplace($marketplace))
                ->select('product_id'))
            ->select('supplier_key')
            ->distinct()
            ->orderBy('supplier_key')
            ->pluck('supplier_key');

        // A registered connector's own displayName() is reused rather than a
        // second, hand-maintained label list -- see SupplierRegistry. A key found
        // in the data but not (or no longer) registered still shows, just without
        // a curated label, so a stale supplier_key never hides a review from this
        // filter.
        return $keys->mapWithKeys(fn (string $key) => [
            $key => $registry->has($key) ? $registry->get($key)->displayName() : ucfirst($key),
        ]);
    }

    /**
     * Candidate G2G products for the picker, filtered by an optional search term.
     *
     * Local only, deliberately -- the catalogue sync (ProcessG2GProductsSync, both
     * its per-brand and per-category discovery paths) is what keeps this table
     * populated, including brands past G2G's per-service brand-listing cap. A live
     * API call from here would make manual mapping depend on G2G's live response
     * time and rate limit on every keystroke, for data the sync should already have.
     */
    public function candidates(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        $candidates = G2GProduct::query()
            ->when($term !== '', fn ($q) => $q->where('product_name', 'like', '%'.$term.'%'))
            ->orderBy('product_name')
            ->limit(50)
            ->get(['product_id', 'product_name']);

        return response()->json(['data' => $candidates]);
    }

    /**
     * Candidates for a G2A mapping, searched from G2A's own cached catalogue
     * (ProcessG2AProductsSync -- "finish the catalogue sync" per the lead's own
     * 10 Nov priority list) the same way candidates() above searches G2G's.
     *
     * Before this, Match Review had no way to search G2A's catalogue at all: the
     * picker only ever queried G2G, and the screen told an operator mapping a
     * G2A product to skip it and use a manual price instead -- so a G2A mapping
     * could only ever be a blind guess at a search term, never a confirmed pick
     * against a real G2A product. Local only, same reasoning as candidates():
     * the sync is what should keep this data current, not a live call per
     * keystroke.
     *
     * Returned under the same {product_id, product_name} shape candidates()
     * uses (G2AProduct's own column is `name`, aliased here) so the existing
     * picker's rendering code needs no change, only which route it calls.
     */
    public function g2aCandidates(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        $candidates = G2AProduct::query()
            ->when($term !== '', fn ($q) => $q->where('name', 'like', '%'.$term.'%'))
            ->orderBy('name')
            ->limit(50)
            ->get(['product_id', 'name as product_name']);

        return response()->json(['data' => $candidates]);
    }

    /**
     * Pin a product to a specific G2G product.
     *
     * Stored rather than applied directly: the mapping itself is written by the
     * sync job, which is the only place that also refreshes pricing and offer
     * attributes. Writing g2g_product_mappings from here would leave those stale.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'marketplace'      => ['nullable', 'string', 'in:g2g,g2a,eneba'],
            'product_id'       => ['required', 'integer', 'exists:products,id'],

            // None of these three are required on their own -- see the
            // "at least one" check just below instead. A brand past G2G's
            // listing cap has no candidate to pick, so an operator may map it
            // by typing the id straight in, or on the marketplaces that match
            // on text, by giving a search term instead; a manual price alone
            // (no matching info at all) is also a complete, valid save -- the
            // client's own ask, so a G2A price can be set without needing to
            // also pin a G2G match that has nothing to do with it.
            'g2g_product_id'   => ['nullable', 'string', 'max:191'],
            'g2g_product_name' => ['nullable', 'string', 'max:255'],
            'search_term'      => ['nullable', 'string', 'max:191'],

            // Pinned by hand, and each one then beats whatever the match resolves.
            'locked_category'       => ['nullable', 'string', 'max:191'],
            'locked_region'         => ['nullable', 'string', 'max:32'],
            'locked_platform'       => ['nullable', 'string', 'max:64'],
            'locked_value'          => ['nullable', 'numeric', 'min:0'],
            'locked_value_currency' => ['nullable', 'string', 'size:3'],

            // A manual retail price, scoped to this one marketplace -- the
            // client's own ask: a price change made for G2A must never leak
            // into G2G's price for the same product, or vice versa. Not the
            // same thing as locked_value above, which is a face value pinned
            // for matching, not a selling price. See PricingEngine::price().
            'manual_price'          => ['nullable', 'numeric', 'min:0'],
            'manual_price_currency' => ['nullable', 'string', 'size:3', 'required_with:manual_price'],

            'note'             => ['nullable', 'string', 'max:1000'],
        ]);

        $hasMatchInfo = ! empty($validated['g2g_product_id']) || ! empty($validated['search_term']);
        $hasPrice     = array_key_exists('manual_price', $validated) && $validated['manual_price'] !== null;

        if (! $hasMatchInfo && ! $hasPrice) {
            return response()->json([
                'status'  => false,
                'message' => 'Give a product to map this to, a search term, or a manual price -- at least one.',
            ], 422);
        }

        $marketplace  = $validated['marketplace'] ?? MarketplaceOrder::MARKETPLACE_G2G;
        $product      = Product::find($validated['product_id']);
        $g2gProductId = null;

        // Accepted here whether it came from the search picker (already a bare id)
        // or was pasted by hand -- a raw id/slug passes through unchanged, a G2G
        // product URL is parsed down to the id it points at.
        if (! empty($validated['g2g_product_id'])) {
            $g2gProductId = $this->extractG2GProductId($validated['g2g_product_id']);

            if ($g2gProductId === null || ! preg_match('/^[A-Za-z0-9_-]{1,191}$/', $g2gProductId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Could not find a valid G2G product ID in that value. Paste the exact product ID, or a G2G product URL that contains it.',
                ], 422);
            }
        }

        $attributes = [
            'locked_category'       => $validated['locked_category'] ?? null,
            'locked_region'         => $validated['locked_region'] ?? null,
            'locked_platform'       => $validated['locked_platform'] ?? null,
            'locked_value'          => $validated['locked_value'] ?? null,
            'locked_value_currency' => isset($validated['locked_value_currency'])
                ? strtoupper($validated['locked_value_currency'])
                : null,
            'manual_price'          => $validated['manual_price'] ?? null,
            'manual_price_currency' => isset($validated['manual_price_currency'])
                ? strtoupper($validated['manual_price_currency'])
                : null,
            'created_by'            => Auth::user()?->email,
            'note'                  => $validated['note'] ?? null,
        ];

        // Matching fields are only touched when matching info was actually
        // given. A price-only save must never clear an existing match, and
        // must never claim "matched by search" with no search text at all --
        // the ternary that used to decide match_method ran unconditionally,
        // so a price-only submission (both g2gProductId and search_term
        // genuinely empty) still stamped METHOD_SEARCH on a row with no
        // search_term to back it.
        if ($hasMatchInfo) {
            $attributes['g2g_product_id']   = $g2gProductId;
            $attributes['g2g_product_name'] = $validated['g2g_product_name'] ?? null;
            $attributes['search_term']      = $validated['search_term'] ?? null;
            $attributes['match_method']     = $g2gProductId === null
                ? MarketplaceProductOverride::METHOD_SEARCH
                : MarketplaceProductOverride::METHOD_PRODUCT_ID;
        }

        $override = MarketplaceProductOverride::updateOrCreate(
            ['marketplace' => $marketplace, 'product_id' => $validated['product_id']],
            $attributes
        );

        // Resolved only when a real match was actually made. A price-only
        // save does not mean the product is matched yet -- marking it
        // resolved regardless would hide it from the review queue while it
        // genuinely still has no G2G/G2A product behind it.
        if ($hasMatchInfo) {
            MarketplaceMatchReview::forMarketplace($marketplace)
                ->where('product_id', $validated['product_id'])
                ->update(['status' => MarketplaceMatchReview::STATUS_RESOLVED]);
        }

        // Publish the mapping immediately rather than leaving it for the next
        // scheduled drift check, which could be hours away. Locked briefly per
        // product (and per marketplace, so a G2G save and a G2A save for the
        // same product never share a lock) so saving the same mapping twice in
        // quick succession (a double click, a resubmit) queues one sync, not two.
        $syncJob = match ($marketplace) {
            MarketplaceOrder::MARKETPLACE_G2G => SyncProductToG2GJob::class,
            MarketplaceOrder::MARKETPLACE_G2A => SyncProductToG2AJob::class,
            default                            => null,
        };

        if ($syncJob !== null && $product !== null) {
            $lock = Cache::lock($marketplace.'-sync-dispatch:'.$product->id, 10);

            if ($lock->get()) {
                $syncJob::dispatch($product);
            }
        }

        return response()->json([
            'status'  => true,
            'message' => $hasMatchInfo
                ? sprintf(
                    'Mapped "%s" to %s. Re-run the sync for this product to publish it.',
                    $product->name ?? 'product',
                    $override->g2g_product_name ?: $override->g2g_product_id
                )
                : sprintf('Price saved for "%s". Re-run the sync for this product to publish it.', $product->name ?? 'product'),
        ]);
    }

    /**
     * The G2G product id out of whatever an operator pasted.
     *
     * A bare id or slug -- what the search picker sends, and what an operator might
     * type from memory -- never contains "/" or "?", so it passes straight through.
     *
     * Anything that does was, until now, treated as a URL copied from G2G's own
     * site and parsed down to the id it pointed at. That parsing existed only for
     * the "Manual G2G Product" paste-a-URL field, now retired (G2G brands are
     * fully synced, so the search picker above always finds a candidate) --
     * commented out below rather than deleted, in case brand coverage ever
     * regresses and this is needed again. A value that still contains "/" or "?"
     * today (nothing in the current UI sends one) is simply refused rather than
     * parsed.
     *
     * private const GENERIC_URL_SEGMENTS = [
     *     'offer', 'offers', 'group', 'groups', 'product', 'products',
     *     'category', 'categories', 'item', 'items', 'detail', 'details',
     *     'view', 'listing', 'listings', 'store', 'shop', 'search', 'browse',
     * ];
     */
    private function extractG2GProductId(string $raw): ?string
    {
        $raw = trim($raw);

        if ($raw === '') {
            return null;
        }

        if (! preg_match('#[/?]#', $raw)) {
            return $raw;
        }

        return null;

        /*
         * $url   = preg_match('#^https?://#i', $raw) ? $raw : 'https://'.ltrim($raw, '/');
         * $parts = parse_url($url);
         *
         * if ($parts === false) {
         *     return null;
         * }
         *
         * if (! empty($parts['query'])) {
         *     parse_str($parts['query'], $query);
         *
         *     foreach (['product_id', 'productId', 'pid'] as $key) {
         *         if (! empty($query[$key])) {
         *             return trim((string) $query[$key]);
         *         }
         *     }
         * }
         *
         * $segments = array_values(array_filter(explode('/', trim($parts['path'] ?? '', '/')), fn ($s) => $s !== ''));
         *
         * if ($segments === []) {
         *     return null;
         * }
         *
         * $candidate = end($segments);
         *
         * return $this->looksLikeG2GProductId($candidate) ? $candidate : null;
         */
    }

    /*
     * Whether a path segment plausibly names a G2G product, rather than a page of
     * G2G's own site. Every real id seen so far is either a UUID or a slug built
     * from more than one word -- "nflx-eur-25-eu", "lgc_game_25055" -- so a single
     * bare word is treated as navigation, not an identifier.
     *
     * OBSOLETE alongside the URL-parsing branch above -- only ever called from
     * it. Left commented out rather than deleted, for the same reason.
     *
     * private function looksLikeG2GProductId(string $segment): bool
     * {
     *     if (in_array(strtolower($segment), self::GENERIC_URL_SEGMENTS, true)) {
     *         return false;
     *     }
     *
     *     $isUuid = (bool) preg_match(
     *         '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
     *         $segment
     *     );
     *
     *     return $isUuid || preg_match('/[-_]/', $segment) === 1;
     * }
     */

    /**
     * Drop an override and put the product back in the queue, so the next sync
     * runs the matcher against it again.
     */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'marketplace' => ['nullable', 'string', 'in:g2g,g2a,eneba'],
            'product_id'  => ['required', 'integer', 'exists:products,id'],
        ]);

        // Scoped, or removing a G2G mapping would silently drop the G2A one too.
        $marketplace = $validated['marketplace'] ?? MarketplaceOrder::MARKETPLACE_G2G;

        MarketplaceProductOverride::forMarketplace($marketplace)
            ->where('product_id', $validated['product_id'])
            ->delete();

        MarketplaceMatchReview::forMarketplace($marketplace)
            ->where('product_id', $validated['product_id'])
            ->update(['status' => MarketplaceMatchReview::STATUS_PENDING]);

        return response()->json([
            'status'  => true,
            'message' => 'Override removed. This product will be matched automatically on the next sync.',
        ]);
    }
}
