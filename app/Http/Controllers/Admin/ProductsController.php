<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\DataTableHelper;
use App\Http\Controllers\Controller;
use App\Jobs\ImportRelogradeProductsJob;
use App\Jobs\SyncProductToG2GJob;
use App\Models\Brand;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProduct;
use App\Models\Product;
use App\Models\SyncLog;
use App\Models\G2GProductMapping;

use App\Services\G2GService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;
use Illuminate\Support\Facades\DB;

class ProductsController extends Controller
{
    /** How long an imported product is still worth pointing out as new. */
    private const NEW_PRODUCT_DAYS = 7;

    public function index()
    {
        $isRunning = SyncLog::where('provider', 'relograde')
            ->where('entity', 'product_sync')
            ->where('status', 'running')
            ->exists();

        return view('admin.products.index', compact('isRunning'));
    }

    public function data(Request $request, \App\Services\Pricing\PricingEngine $pricingEngine)
    {
        // supplierOffers is eager loaded so each row can price itself from the offer
        // a purchase would actually use, without a query per product.
        $query = Product::with('brand', 'g2gMapping', 'supplierOffers')->latest();

        // Matched on the slug the catalogue actually stores. This filtered on
        // `brand_id`, which the multi-supplier sync never populates, so selecting a
        // brand returned nothing at all.
        $brand = $request->brand_id ?? $request->brand;
        if (! empty($brand)) {
            $query->where('brand_slug', $brand);
        }

        // Which supplier carries it. Asked for by the client: with four suppliers
        // feeding one catalogue there was no way to see whose stock is whose.
        if (! empty($request->supplier)) {
            $query->whereHas('supplierOffers', fn ($q) => $q->where('supplier_key', $request->supplier));
        }

        // One of the seven storefront categories from the brand portfolio. The
        // supplier's own wording stays in `category`; this filters on ours, which is
        // the one the storefront navigation will be built from.
        if (! empty($request->store_category)) {
            $query->where('store_category', $request->store_category);
        }

        /*
         * How ready a product is to be shown.
         *
         * The list the sourcing work runs off: the client's standard is imagery, video
         * and a description on everything, and the suppliers only cover part of it.
         */
        if ($request->media === 'low_resolution') {
            // Not a media_status value on its own — a product with a small cover and
            // nothing else missing is still "partial", just for a more specific reason
            // than the bucket says. Matched on the gap text media_gaps is built from in
            // MediaRequirements::gapsFor(), so this stays in sync with that list rather
            // than a separate hardcoded reason string.
            $query->where('media_gaps', 'like', '%low-resolution%');
        } elseif (! empty($request->media)) {
            $query->where('media_status', $request->media);
        }

        // Just the recent arrivals, so a sync run can be reviewed rather than guessed at.
        if ($request->added === 'recent') {
            $query->where('created_at', '>=', now()->subDays(self::NEW_PRODUCT_DAYS));
        }

        // Which region a product redeems in. Asked for by the client on 25 Aug, for
        // both this screen and listings, since region now decides storefront reach.
        if (! empty($request->region)) {
            $query->where('region_code', $request->region);
        }

        // Who would see this on the storefront. Nothing to do with the marketplaces,
        // which carry the whole catalogue without restriction.
        if (! empty($request->storefront)) {
            $query->where('storefront_visibility', $request->storefront);
        }

        $status = $request->status;

        if ($status !== null && $status !== '') {
            $query->where('is_available', $status);
        }

        $isSynced = $request->is_synced;
        if ($isSynced !== null && $isSynced !== '') {
            if ($isSynced == '1') {
                $query->where('is_edited', 0);
            } else {
                $query->where('is_edited', 1);
            }
        }

        /*
         * The "G2G exists" filter is gone, at the client's request on 25 Aug.
         *
         * Whether a product is listed on a marketplace is the listings screen's
         * question, and answering it in two places invited them to disagree. This
         * screen is the catalogue: what we can source, and what the storefront would
         * show. Listings decides what is on sale where.
         */

        DataTableHelper::applyDateFilter($query, $request);
        return DataTables::of($query)
            /*
             * Products imported recently are marked, at the client's request on
             * 25 Aug: "there is no label, indicator or filter to show new added
             * products and what they are". Syncs run continuously and thousands of
             * rows appear silently, so without this there is no way to see what a
             * run actually brought in.
             */
            ->editColumn('name', function ($row) {
                $isNew = $row->created_at && $row->created_at->gt(now()->subDays(self::NEW_PRODUCT_DAYS));
                $badge = $isNew
                    ? '<span class="custom-badge badge-available ms-2" title="Imported '.$row->created_at->diffForHumans().'">New</span>'
                    : '';

                if ($row->is_edited) {
                    return '
                    <div class="product-name-container">
                        <span class="modern-lock-wrapper" title="Manual Override (Locked)">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="modern-lock-icon">
                                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                            </svg>
                        </span>
                        <span class="product-text-name">'.$row->name.'</span>'.$badge.'
                    </div>';
                }

                return '<div class="product-name-container"><span class="product-text-name">'.$row->name.'</span>'.$badge.'</div>';
            })
            ->setRowClass(function ($row) {
                $classes = [];
                
                if ($row->is_edited) {
                    $classes[] = 'edited-row';
                }
                
                if ($row->g2gMapping && $row->g2gMapping->status === 'synced') {
                    $classes[] = 'table-success';
                }

                return implode(' ', $classes);
            })
            /*
             * What it costs, what we would sell it for, and the margin between.
             *
             * Two things were wrong before. The cost came from the stored
             * `price_amount`, which goes stale when an offer is retired and left
             * products reading 0.00 while their suppliers quoted real prices. And
             * the sell price only appeared once a product had been synced to G2G,
             * so the markup architecture was invisible for everything else — which
             * is exactly what the client could not find.
             *
             * Now the cost comes from the offer a purchase would use, and the sell
             * price is computed from the markup rules whether or not anything has
             * been listed yet.
             */
            ->addColumn('supplier_price', function ($row) use ($pricingEngine) {
                $offer = $row->bestOffer();

                if (! $offer) {
                    // No supplier carries it, so there is nothing to price. Saying so
                    // is more useful than showing a stale figure or a bare 0.00.
                    return '<div class="price-card-wrapper"><span class="badge bg-light-secondary text-muted px-2 py-1">'
                        .'No supplier stock</span></div>';
                }

                $currency = strtoupper((string) ($offer->currency ?: 'USD'));
                $cost     = (float) $offer->cost_price;

                try {
                    $priced    = $pricingEngine->price($row, ['supplier_key' => $offer->supplier_key]);
                    $sellPrice = $priced->listPrice;
                    $markup    = $priced->markupPercent;
                    $profit    = $priced->grossProfit;
                    // The sell side is standardised on the retail currency, which is
                    // not necessarily what the supplier charges in.
                    $sellCurrency = $priced->listCurrency ?: $currency;
                } catch (\Throwable $e) {
                    $sellPrice    = null;
                    $markup       = null;
                    $profit       = null;
                    $sellCurrency = $currency;
                }

                $html = '<div class="price-card-wrapper">';

                if ($row->face_value_amount) {
                    $html .= '<div class="price-item">
                        <span class="price-label">Face Value:</span>
                        <span class="price-val">'.number_format((float) $row->face_value_amount, 2).' '
                        .e(strtoupper((string) ($row->face_value_currency ?: $currency))).'</span>
                    </div>';
                }

                $html .= '<div class="price-item">
                        <span class="price-label">Cost ('.e(ucfirst($offer->supplier_key)).'):</span>
                        <span class="price-val">'.number_format($cost, 2).' '.e($currency).'</span>
                    </div>';

                if ($sellPrice !== null) {
                    $html .= '<div class="text-center">
                            <span class="profit-badge">+'.number_format((float) $profit, 2).' '.e($sellCurrency)
                            .' ('.number_format((float) $markup, 0).'%)</span>
                        </div>
                        <div class="price-item final-g2g-row">
                            <span class="price-label">Sell Price:</span>
                            <span class="price-val">'.number_format((float) $sellPrice, 2).' '.e($sellCurrency).'</span>
                        </div>';
                }

                return $html.'</div>';
            })
            /* Which suppliers carry it, so four catalogues in one list stay legible. */
            ->addColumn('suppliers', function ($row) {
                $keys = $row->supplierOffers
                    ->where('stock_available', true)
                    ->where('is_paused', false)
                    ->pluck('supplier_key')
                    ->unique();

                if ($keys->isEmpty()) {
                    return '<span class="text-muted" style="font-size:0.75rem;">none</span>';
                }

                return $keys->map(fn ($k) => '<span class="badge bg-light-primary text-primary px-2 py-1 me-1" '
                    .'style="font-size:0.68rem;">'.e(ucfirst($k)).'</span>')->implode('');
            })
            ->editColumn('created_at', function ($row) {
                return DataTableHelper::formatDateTime($row->created_at);
            })
            /*
             * The brand as the catalogue records it.
             *
             * `$row->brand` is a relation to the legacy `brands` table, which the
             * multi-supplier sync does not populate, so every row read "-" while the
             * product itself carried a perfectly good brand slug.
             */
            ->addColumn('brand', function ($row) {
                if ($row->brand?->name) {
                    return $row->brand->name;
                }

                return $row->brand_slug
                    ? \Illuminate\Support\Str::title(str_replace('-', ' ', $row->brand_slug))
                    : '-';
            })
            ->editColumn('price_currency', function ($row) {
                return $row->price_currency ? strtoupper($row->price_currency) : '-';
            })
            /*
             * The storefront category, with the supplier's own wording beneath it.
             *
             * Both are worth seeing: ours drives what is sold and where it appears,
             * theirs is what their support desk recognises when something needs
             * chasing. A product that cannot be listed says so here rather than
             * looking identical to one that simply has not been listed yet.
             */
            ->editColumn('category', function ($row) {
                if (! $row->store_category && ! $row->category) {
                    return '-';
                }

                $html = '<div class="d-flex flex-column">';

                if ($row->store_category) {
                    $html .= '<span class="fw-semibold">'.e(\App\Services\Catalog\StoreCategory::label($row->store_category)).'</span>';
                }

                if ($row->category) {
                    $html .= '<span class="text-muted" style="font-size:0.75rem;">'.e(ucwords(str_replace('-', ' ', $row->category))).'</span>';
                }

                // Storefront reach, said plainly. A marketplace listing is unaffected
                // by any of this, so the wording avoids the word "listable" entirely.
                $badge = match ($row->storefront_visibility) {
                    \App\Services\Catalog\StoreCategory::VISIBLE_IN_REGION => ['badge-pending', 'Storefront: '.strtoupper((string) $row->region_code).' only'],
                    \App\Services\Catalog\StoreCategory::HIDDEN           => ['badge-unavailable', 'Not on storefront'],
                    default                                                => null,
                };

                if ($badge) {
                    $html .= '<span class="custom-badge '.$badge[0].' mt-1" title="'.e($row->storefront_note ?? '').'">'.e($badge[1]).'</span>';
                }

                return $html.'</div>';
            })
            /*
             * Whether this product is fit to show, and what it still needs.
             *
             * Named gaps rather than a tick or a cross: "needs a trailer" is something
             * somebody can go and find, "incomplete" is not.
             */
            ->addColumn('media', function ($row) {
                $status = $row->media_status ?: \App\Services\Catalog\MediaRequirements::MISSING;

                $class = match ($status) {
                    \App\Services\Catalog\MediaRequirements::READY   => 'badge-available',
                    \App\Services\Catalog\MediaRequirements::PARTIAL => 'badge-pending',
                    default                                            => 'badge-unavailable',
                };

                $html = '<div class="d-flex flex-column gap-1">'
                    .'<span class="custom-badge '.$class.'">'
                    .e(\App\Services\Catalog\MediaRequirements::label($status)).'</span>';

                if ($row->media_gaps) {
                    $html .= '<small class="text-muted" style="font-size:0.7rem;">Needs '.e($row->media_gaps).'</small>';
                }

                if ($row->media_source) {
                    $html .= '<small class="text-muted" style="font-size:0.68rem;">from '.e(str_replace('_', ' ', $row->media_source)).'</small>';
                }

                return $html.'</div>';
            })
            ->addColumn('status_badge', function ($row) {
                if ($row->is_available) {
                    return '<span class="custom-badge badge-available">Available</span>';
                }

                return '<span class="custom-badge badge-unavailable">Unavailable</span>';
            })
            ->addColumn('is_stocked', function ($row) {
                if ($row->is_stocked) {
                    return '<span class="custom-badge badge-available">Stocked</span>';
                }

                return '<span class="custom-badge badge-unavailable">Out Of Stocked</span>';
            })
            ->addColumn('action', function ($row) {
                $syncButton = '';

                if ($row->is_edited) {
                    $syncButton = '
                        <button
                            type="button"
                            class="action-btn sync-btn syncProduct"
                            data-id="'.$row->id.'"
                            title="Sync Product">
                            <i class="ti ti-refresh"></i>
                        </button>
                    ';
                }

                $livePricingButton = '';
                
                // --- NEW CONDITION: Only show live pricing if mapping status is synced ---
                if ($row->g2gMapping && $row->g2gMapping->status === 'synced') {
                    $livePricingButton = '
                        <button type="button" 
                            class="action-btn check-rates-btn btn-check-live-pricing" 
                            data-id="'.$row->id.'" 
                            title="Check Competitor Live Pricing"
                            style="background-color: rgba(13, 110, 253, 0.1); color: #0d6efd; border: none;">
                            <i class="ti ti-trending-up"></i>
                        </button>
                    ';
                }

            return '
                <div class="action-buttons">
                  '.$syncButton.'
                  '.$livePricingButton.'
                    <a href="'.route('admin.products.view', $row->id).'"
                        class="action-btn view-btn"
                        title="View">
                        <i class="ti ti-eye"></i>
                    </a>
                    <a href="'.route('admin.products.edit', $row->id).'"
                        class="action-btn edit-btn"
                        title="Edit">
                        <i class="ti ti-pencil"></i>
                    </a>
                    <button
                        type="button"
                        class="action-btn delete-btn deleteProduct"
                        data-id="'.$row->id.'"
                        title="Delete">
                        <i class="ti ti-trash"></i>
                    </button>
                </div>';
            })
            ->rawColumns(['id', 'status_badge', 'action', 'created_at', 'name', 'price_currency', 'category', 'media', 'supplier_price', 'suppliers', 'is_stocked'])
            ->make(true);
    }

    public function view(Product $product)
    {
        return view('admin.products.view', compact('product'));
    }

    public function edit(Product $product)
    {
        $brands = Brand::orderBy('name')->get();

        return view('admin.products.edit', compact(
            'product',
            'brands'
        ));
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'retail_value' => ['nullable', 'numeric'],
        ]);

        $validated['is_available'] = $request->has('is_available');
        $validated['is_virtual'] = $request->has('is_virtual');
        $validated['live_feed'] = $request->has('live_feed');
        $validated['is_edited'] = 1;

        $product->update($validated);

        return response()->json([
            'status' => true,
            'message' => 'Product updated successfully',
            'redirect' => route('admin.products.index'),
        ]);
    }

    public function destroy(Product $product)
    {
        try {
            $product->delete();

            return response()->json([
                'status' => true,
                'message' => 'Product deleted successfully',
            ]);

        } catch (\Exception $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);

        }
    }

    public function importProducts()
    {
        $running = SyncLog::where('provider', 'relograde')
            ->where('entity', 'product_sync')
            ->where('status', 'running')
            ->exists();

        if ($running) {
            return response()->json([
                'status' => false,
                'message' => 'Import already running',
            ], 400);
        }

        ImportRelogradeProductsJob::dispatch();

        return response()->json([
            'status' => true,
            'message' => 'Import successfully dispatched to pipeline.',
        ]);
    }

    /**
     * Progress of the product import, polled by the listings screen.
     *
     * The route existed and this method did not, so every poll from
     * g2g-listings/index.blade.php returned a 500 and the progress indicator never
     * moved. Matched to the same provider and entity that importProducts() writes,
     * or it would report on the wrong pipeline.
     */
    public function importStatus(): JsonResponse
    {
        $log = SyncLog::where('provider', 'relograde')
            ->where('type', 'import')
            ->where('entity', 'product_sync')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'status'  => $log->status ?? 'none',
            'message' => $log->message ?? '',
        ]);
    }

    public function stopImport()
    {
        $log = SyncLog::where('provider', 'relograde')
            ->where('entity', 'product_sync')
            ->where('status', 'running')
            ->latest()
            ->first();

        if (! $log) {
            return response()->json([
                'status' => false,
                'message' => 'No active product import process found.',
            ], 400);
        }

        $log->update([
            'stop_requested' => true,
            'status' => 'stopped',
            'completed_at' => now(),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Product import stop command sent successfully.',
        ]);
    }

    /**
     * Record assets someone has sourced for a product.
     *
     * Tahir's plan for Phase 3: press kits and official trailers where they exist, and
     * anything without public assets flagged to the client to source. This is where
     * what comes back gets recorded, marked as sourced by hand rather than by a
     * supplier, so an upgrade pass can tell the two apart later.
     */
    public function updateMedia(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'image_url'   => 'nullable|url|max:1000',
            'gallery'     => 'nullable|string',
            'video_url'   => 'nullable|url|max:1000',
            'description' => 'nullable|string|max:5000',
        ]);

        $gallery = array_values(array_filter(array_map(
            'trim',
            preg_split('/\r\n|\r|\n/', (string) ($validated['gallery'] ?? ''))
        )));

        $product->forceFill(array_filter([
            'image_url'    => $validated['image_url'] ?? null,
            'gallery'      => $gallery ?: null,
            'video_url'    => $validated['video_url'] ?? null,
            'description'  => $validated['description'] ?? null,
            'media_source' => \App\Services\Catalog\MediaRequirements::SOURCE_MANUAL,
        ], fn ($v) => $v !== null))->save();

        $status = \App\Services\Catalog\MediaRequirements::refresh($product->refresh());

        return response()->json([
            'status'  => 'success',
            'message' => 'Assets saved. '.\App\Services\Catalog\MediaRequirements::label($status).'.',
            'gaps'    => $product->media_gaps,
        ]);
    }

    /**
     * Mark a product as raised with the client for sourcing.
     *
     * Recorded so the same product is not raised twice, and so a list of what has
     * been asked for can be produced without anyone keeping it in their head.
     */
    public function flagMedia(Product $product): JsonResponse
    {
        $product->forceFill(['media_flagged_at' => now()])->save();

        return response()->json(['status' => 'success', 'message' => 'Flagged for sourcing.']);
    }

    public function syncSingleProduct(Product $product)
    {
        if (! $product->g2gMapping()->exists()) {
            $product->g2gMapping()->create([
                'profit_margin' => 15.00,
                'status' => 'pending',
            ]);
            $product->unsetRelation('g2gMapping');
        }

        SyncProductToG2GJob::dispatch($product);

        return response()->json([
            'status' => true,
            'message' => 'Product synchronization process dispatched to queue.',
        ]);
    }

    public function syncBulkProducts(Request $request)
    {
        $ids = $request->ids ?? [];

        if (empty($ids)) {
            return response()->json(['status' => false, 'message' => 'No products selected.'], 400);
        }

        $products = Product::whereIn('id', $ids)->get();

        foreach ($products as $product) {
            if (! $product->g2gMapping()->exists()) {
                $product->g2gMapping()->create([
                    'profit_margin' => 15.00,
                    'status' => 'pending',
                ]);
            }

            SyncProductToG2GJob::dispatch($product);
        }

        return response()->json([
            'status' => true,
            'message' => 'Bulk synchronization started successfully.',
            'products' => $products->map(function ($p) {
                return ['id' => $p->id, 'name' => $p->name];
            }),
        ]);
    }

    public function getLivePricing12132121($id, G2GService $g2gService)
    {    
        try {
            Log::info("=== LIVE PRICING PROCESS STARTED ===", ['product_id' => $id]);

            // // 1. Fetch Local Product
            // $localProduct = Product::find($id);
            
            // if (!$localProduct) {
            //     Log::warning("Live Pricing Error: Local product ID {$id} not found.");

            //     return response()->json([
            //         'status'  => false,
            //         'message' => 'Local product record not found.',
            //     ], 404);
            // }

            // // 2. Fetch Mapping using G2GProductMapping Model
            // $mapping = G2GProductMapping::where('product_id', $localProduct->id)->first();

            // if (!$mapping || empty($mapping->g2g_product_id)) {
            //     Log::notice("Live Pricing Error: Product ID {$id} is not mapped with G2G.");

            //     return response()->json([
            //         'status'  => false,
            //         'message' => 'This product is not yet mapped with G2G. Please complete product mapping first.',
            //     ], 400);
            // }

            // $g2gProductId = $mapping->g2g_product_id;
            // $currency = !empty($localProduct->price_currency) ? strtoupper($localProduct->price_currency) : 'EUR';

            // // 3. Smart Resolve: Find Single Matching Attribute
            // $attributes = [];

            // // Priority 1: Check if explicit attribute_id exists in mapping table
            // if (!empty($mapping->attribute_id) && !empty($mapping->attribute_group_id)) {
            //     $attributes[] = [
            //         'attribute_group_id' => (string) $mapping->attribute_group_id,
            //         'attribute_id'       => (string) $mapping->attribute_id,
            //     ];
            // } 
            // // Priority 2: Check JSON attributes in mapping table (Take the 1st active one)
            // elseif (!empty($mapping->attributes)) {
            //     $jsonAttrs = is_array($mapping->attributes) ? $mapping->attributes : json_decode($mapping->attributes, true);
            //     if (!empty($jsonAttrs) && isset($jsonAttrs[0])) {
            //         $attributes[] = $jsonAttrs[0];
            //     }
            // }

            // // Priority 3: Fallback - Search relation table for active attribute
            // if (empty($attributes)) {
            //     $dbAttributes = DB::table('g2g_product_attribute_relations')
            //         ->where('product_id', $g2gProductId)
            //         ->get();

            //     foreach ($dbAttributes as $rel) {
            //         $testAttr = [[
            //             'attribute_group_id' => (string) $rel->attribute_group_id,
            //             'attribute_id'       => (string) $rel->attribute_id,
            //         ]];

            //         // Check if this specific attribute has live pricing/offers
            //         $checkPricing = $g2gService->fetchMarketOffers($g2gProductId, $testAttr, $currency);
                    
            //         if (!$checkPricing && method_exists($g2gService, 'fetchMarketPricing')) {
            //             $checkPricing = $g2gService->fetchMarketPricing($g2gProductId, $testAttr, $currency);
            //             if (isset($checkPricing['payload']['lowest_prices']) && !empty($checkPricing['payload']['lowest_prices'])) {
            //                 $attributes = $testAttr;
            //                 break; // Active offers found!
            //             }
            //         } elseif (!empty($checkPricing['offers'])) {
            //             $attributes = $testAttr;
            //             break; // Active offers found!
            //         }
            //     }

            //     // If no active seller offer matched, fallback to 1st attribute entry
            //     if (empty($attributes) && count($dbAttributes) > 0) {
            //         $attributes[] = [
            //             'attribute_group_id' => (string) $dbAttributes[0]->attribute_group_id,
            //             'attribute_id'       => (string) $dbAttributes[0]->attribute_id,
            //         ];
            //     }
            // }

            // Log::info("G2G API Payload Prepared", [
            //     'product_id'          => $id,
            //     'g2g_product_id'      => $g2gProductId,
            //     'currency'            => $currency,
            //     'selected_attributes' => $attributes
            // ]);

            // // 4. Fetch Live Market Offers
            $g2gProductId = 'f794d607-d6f1-4e8d-b1e1-73f7067a71af';
            $currency = 'eur';
           
            $attributes = [
                [
                    'attribute_group_id' => '8d86a9a1-42a4-427a-8e7b-7147cf99efc0',
                    'attribute_id'       => '50c68d79',
                ]
            ];
            $marketData = $g2gService->fetchMarketOffers($g2gProductId, $attributes, $currency);
            dd($marketData);
            if (!$marketData && method_exists($g2gService, 'fetchMarketPricing')) {
                $rawPricing = $g2gService->fetchMarketPricing($g2gProductId, $attributes, $currency);
                if (isset($rawPricing['payload'])) {
                    $marketData = [
                        'pricing' => $rawPricing['payload'],
                        'offers'  => $rawPricing['payload']['lowest_prices'] ?? []
                    ];
                }
            }

            if (!$marketData) {
                Log::error("G2G Market Pricing Failure for G2G Product ID {$g2gProductId}");

                return response()->json([
                    'status'  => false,
                    'message' => 'No active market competitor logs streaming from G2G marketplace at this moment.',
                ], 404);
            }

            $pricing = $marketData['pricing'] ?? [];
            $rawSellers = $marketData['offers'] ?? $pricing['lowest_prices'] ?? [];

            if (empty($rawSellers)) {
                Log::warning("No active seller offers available for G2G Product ID: {$g2gProductId}");

                return response()->json([
                    'status'  => false,
                    'message' => 'No active market competitor offers available for this item currently.',
                ], 404);
            }

            $formattedSellers = [];
            foreach ($rawSellers as $seller) {
                $formattedSellers[] = [
                    'username'   => $seller['username'] ?? $seller['seller_name'] ?? $seller['seller_username'] ?? 'Anonymous Seller',
                    'unit_price' => (float) ($seller['unit_price'] ?? $seller['price'] ?? 0),
                    'stock'      => $seller['converted_quantity'] ?? $seller['stock'] ?? null,
                ];
            }

            usort($formattedSellers, function ($a, $b) {
                return $b['unit_price'] <=> $a['unit_price'];
            });

            Log::info("Live Pricing Fetched Successfully!", [
                'total_sellers' => count($formattedSellers)
            ]);

            // 7. Return Successful Response
            return response()->json([
                'status' => true,
                'data'   => [
                    'g2g_product_id'         => $g2gProductId,
                    'currency'               => $currency,
                    'recommended_price'      => $pricing['recommended_price'] ?? null,
                    'last_transaction_price' => $pricing['last_transaction_price'] ?? null,
                    'total_sellers'          => count($formattedSellers),
                    'sellers'                => $formattedSellers,
                    
                ]
            ]);

        } catch (\Throwable $e) {
            Log::error("G2G Live Pricing Exception [Product ID: {$id}]: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'An internal server error occurred while processing market pricing: ' . $e->getMessage(),
            ], 500);
        }
    }
    
    public function getLivePricing($id, G2GService $g2gService)
    {    
        try {
            $mapping = G2GProductMapping::where('product_id', $id)->first();
            
            if (!$mapping || empty($mapping->g2g_product_id)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'G2G Product Mapping database record not found for this product.'
                ], 404);
            }

            $g2gProductId = $mapping->g2g_product_id;
            $currency     = !empty($mapping->face_value_currency) ? strtoupper($mapping->face_value_currency) : 'EUR';
            
            $attributes = [];
            if (!empty($mapping->attribute_group_id) && !empty($mapping->attribute_id)) {
                $attributes[] = [
                    'attribute_group_id' => $mapping->attribute_group_id,
                    'attribute_id'       => $mapping->attribute_id,
                ];
            }

            $marketData = $g2gService->fetchMarketOffers($g2gProductId, $attributes, $currency);

            if (!$marketData) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Failed to fetch market data from G2G API.'
                ], 400);
            }

            $pricing          = $marketData['pricing'] ?? [];
            $formattedSellers = $marketData['offers'] ?? [];

            return response()->json([
                'status' => true,
                'data'   => [
                    'g2g_product_id'         => $g2gProductId,
                    'currency'               => $currency,
                    'recommended_price'      => $pricing['recommended_price'] ?? 0,
                    'last_transaction_price' => $pricing['last_transaction_price'] ?? 0,
                    'total_sellers'          => count($formattedSellers),
                    'lowest_prices'          => $formattedSellers,
                    'sellers'                => $formattedSellers,
                ]
            ]);

        } catch (\Throwable $e) {
            Log::error("G2G Live Pricing Exception for Product ID {$id}: " . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'Failed to fetch live pricing: ' . $e->getMessage()
            ], 500);
        }
    }
}