<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceMatchReview;
use App\Models\MarketplaceOrder;
use App\Models\G2GProduct;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        $reviews = MarketplaceMatchReview::with('product')
            ->forMarketplace($marketplace)
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->forActiveProduct($marketplace)
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return view('admin.match-reviews.index', [
            'reviews'        => $reviews,
            'status'         => $status,
            'marketplace'    => $marketplace,
            'marketplaces'   => ['g2g' => 'G2G', 'g2a' => 'G2A', 'eneba' => 'Eneba'],
            'pendingCount'   => MarketplaceMatchReview::forMarketplace($marketplace)->where('status', MarketplaceMatchReview::STATUS_PENDING)->forActiveProduct($marketplace)->count(),
            'resolvedCount'  => MarketplaceMatchReview::forMarketplace($marketplace)->where('status', MarketplaceMatchReview::STATUS_RESOLVED)->forActiveProduct($marketplace)->count(),
            'overrideCount'  => MarketplaceProductOverride::forMarketplace($marketplace)->count(),
        ]);
    }

    /**
     * Candidate G2G products for the picker, filtered by an optional search term.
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

            // Not required. A brand past G2G's listing cap has no candidate to pick,
            // so an operator may map it by typing the id straight in, or on the
            // marketplaces that match on text, by giving a search term instead.
            'g2g_product_id'   => ['nullable', 'string', 'max:191', 'required_without:search_term'],
            'g2g_product_name' => ['nullable', 'string', 'max:255'],
            'search_term'      => ['nullable', 'string', 'max:191', 'required_without:g2g_product_id'],

            // Pinned by hand, and each one then beats whatever the match resolves.
            'locked_category'       => ['nullable', 'string', 'max:191'],
            'locked_region'         => ['nullable', 'string', 'max:32'],
            'locked_platform'       => ['nullable', 'string', 'max:64'],
            'locked_value'          => ['nullable', 'numeric', 'min:0'],
            'locked_value_currency' => ['nullable', 'string', 'size:3'],

            'note'             => ['nullable', 'string', 'max:1000'],
        ]);

        $marketplace = $validated['marketplace'] ?? MarketplaceOrder::MARKETPLACE_G2G;
        $product     = Product::find($validated['product_id']);

        $override = MarketplaceProductOverride::updateOrCreate(
            ['marketplace' => $marketplace, 'product_id' => $validated['product_id']],
            [
                'g2g_product_id'        => $validated['g2g_product_id'] ?? null,
                'g2g_product_name'      => $validated['g2g_product_name'] ?? null,
                'search_term'           => $validated['search_term'] ?? null,
                'match_method'          => empty($validated['g2g_product_id'])
                    ? MarketplaceProductOverride::METHOD_SEARCH
                    : MarketplaceProductOverride::METHOD_PRODUCT_ID,
                'locked_category'       => $validated['locked_category'] ?? null,
                'locked_region'         => $validated['locked_region'] ?? null,
                'locked_platform'       => $validated['locked_platform'] ?? null,
                'locked_value'          => $validated['locked_value'] ?? null,
                'locked_value_currency' => isset($validated['locked_value_currency'])
                    ? strtoupper($validated['locked_value_currency'])
                    : null,
                'created_by'            => Auth::user()?->email,
                'note'                  => $validated['note'] ?? null,
            ]
        );

        MarketplaceMatchReview::forMarketplace($marketplace)
            ->where('product_id', $validated['product_id'])
            ->update(['status' => MarketplaceMatchReview::STATUS_RESOLVED]);

        // Publish the mapping immediately rather than leaving it for the next
        // scheduled drift check, which could be hours away. Locked briefly per
        // product so saving the same mapping twice in quick succession (a double
        // click, a resubmit) queues one sync, not two.
        if ($marketplace === MarketplaceOrder::MARKETPLACE_G2G && $product !== null) {
            $lock = Cache::lock('g2g-sync-dispatch:'.$product->id, 10);

            if ($lock->get()) {
                SyncProductToG2GJob::dispatch($product);
            }
        }

        return response()->json([
            'status'  => true,
            'message' => sprintf(
                'Mapped "%s" to %s. Re-run the sync for this product to publish it.',
                $product->name ?? 'product',
                $override->g2g_product_name ?: $override->g2g_product_id
            ),
        ]);
    }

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
