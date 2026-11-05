<?php

namespace App\Http\Controllers\Admin;

use App\Models\G2GOffer;
use App\Models\G2GProductMapping;
use App\Models\G2GService as G2GServiceModel;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceProductOverride;
use App\Models\SyncLog;
use App\Services\G2GService;
use App\Jobs\DeleteG2GOfferJob;
use App\Jobs\SyncProductToG2GJob;
use App\Services\Exceptions\AttributeUnresolvedException;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Yajra\DataTables\Facades\DataTables;
use App\Helpers\DataTableHelper;
use App\Jobs\ProcessG2GOffersSync;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class G2GOfferController extends Controller
{
    private const BULK_DELETE_LIMIT = 500;

    public function index()
    {
        $services = G2GServiceModel::orderBy('service_name')
            ->get()
            ->map(function ($service) {
                $service->offers_count = G2GOffer::where('service_id', $service->service_id)->count();
                return $service;
            });

        $isRunning = SyncLog::where('provider', 'g2g')
            ->where('entity', 'offer_sync')
            ->where('status', 'running')
            ->exists();

        return view('admin.g2g-offers.index', compact('services', 'isRunning'));
    }

    public function data(Request $request)
    {
        $query = G2GOffer::query()->latest();

        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->brand_id);
        }

        if ($request->filled('service_id')) {
            $query->where('service_id', $request->service_id);
        }

        // Client request: filter offers by connected marketplace (G2G, G2A,
        // Gamivo). Rows only exist here for a marketplace once its own sync
        // writes into this table -- today that's G2G only.
        if ($request->filled('marketplace')) {
            $query->where('marketplace', $request->marketplace);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        DataTableHelper::applyDateFilter($query, $request);

        return DataTables::eloquent($query)
            ->addIndexColumn()
            ->editColumn('created_at', function ($row) {
                return DataTableHelper::formatDateTime($row->created_at);
            })
            ->editColumn('unit_price', function ($row) {
                return number_format($row->unit_price, 2);
            })
            ->addColumn('sale', function ($row) {
                return $row->available_qty;
            })
            ->addColumn('action', function ($row) {
                return '
                    <div class="action-buttons">
                        <a href="' . route('admin.g2g.offers.view', $row->id) . '"
                            class="action-btn view-btn"
                            title="View">
                            <i class="ti ti-eye"></i>
                        </a>
                        <a href="' . route('admin.g2g.offers.edit', $row->id) . '"
                            class="action-btn edit-btn"
                            title="Edit" style="margin-left: 5px; color: #ffc107;">
                            <i class="ti ti-edit"></i>
                        </a>
                        <button
                            type="button"
                            class="action-btn delete-btn deleteOffer"
                            data-url="' . route('admin.g2g.offers.delete', $row->id) . '"
                            data-title="' . e($row->offer_title) . '"
                            title="Delete">
                            <i class="ti ti-trash"></i>
                        </button>
                    </div>
                ';
            })
            ->rawColumns(['action'])
            ->make(true);
    }

    public function view(G2GOffer $offer)
    {
        return view('admin.g2g-offers.view', compact('offer'));
    }

    public function edit(G2GOffer $offer)
    {
        $offer->load(['product', 'brand', 'service']);

        return view('admin.g2g-offers.edit', compact('offer'));
    }

    public function update(Request $request, G2GOffer $offer, G2GService $g2gService)
    {
        $request->validate([
            'offer_title' => 'required|string|max:255',
            'description' => 'required|string|min:10',
            'currency' => 'required|string|size:3',
            'unit_price' => 'required|numeric|min:0.01',
            'api_qty' => 'required|integer|min:0',
            'min_qty' => 'required|integer|min:1',
            'low_stock_alert_qty' => 'required|integer|min:0',
            'sales_territory_type' => 'required|in:global,by_country,exclusion',
            'countries' => 'nullable|string',
            'wholesale_min' => 'nullable|array|max:3',
            'wholesale_min.*' => 'nullable|integer|min:1',
            'wholesale_max' => 'nullable|array',
            'wholesale_max.*' => 'nullable|integer|max:100',
            'wholesale_price' => 'nullable|array',
            'wholesale_price.*' => 'nullable|numeric|min:0.01',
            'other_currency' => 'nullable|array',
            'other_price' => 'nullable|array',
            'other_wholesale_currency' => 'nullable|array',
        ]);

        $wholesalePrices = array_values(array_filter($request->input('wholesale_price', [])));
        $mainPrice = (float) $request->unit_price;

        if (!empty($wholesalePrices)) {
            if ((float) $wholesalePrices[0] >= $mainPrice) {
                return response()->json([
                    'errors' => ['wholesale_price.0' => ['Wholesale Tier 1 price must be less than the main Unit Price.']]
                ], 422);
            }
            if (isset($wholesalePrices[1]) && (float) $wholesalePrices[1] >= (float) $wholesalePrices[0]) {
                return response()->json([
                    'errors' => ['wholesale_price.1' => ['Tier 2 unit_price must be lesser than previous unit_price (Tier 1).']]
                ], 422);
            }
            if (isset($wholesalePrices[2]) && (float) $wholesalePrices[2] >= (float) $wholesalePrices[1]) {
                return response()->json([
                    'errors' => ['wholesale_price.2' => ['Tier 3 unit_price must be lesser than previous unit_price (Tier 2).']]
                ], 422);
            }
        }

        try {
            $countriesInput = $request->input('countries');
            $countriesArray = $countriesInput ? array_filter(array_map('trim', explode(',', strtolower($countriesInput)))) : [];

            $salesTerritory = [
                'settings_type' => $request->sales_territory_type,
                'countries' => $request->sales_territory_type === 'global' ? [] : array_values($countriesArray)
            ];

            $wholesaleDetails = [];
            if ($request->has('wholesale_min')) {
                foreach ($request->wholesale_min as $index => $minVal) {
                    if (!empty($minVal) && !empty($request->wholesale_max[$index]) && !empty($request->wholesale_price[$index])) {
                        $wholesaleDetails[] = [
                            'min' => (int) $minVal,
                            'max' => (int) $request->wholesale_max[$index],
                            'unit_price' => (float) $request->wholesale_price[$index]
                        ];
                    }
                }
            }

            $otherPricing = [];
            if ($request->has('other_currency')) {
                foreach ($request->other_currency as $index => $curr) {
                    if (!empty($curr) && !empty($request->other_price[$index])) {
                        $otherPricing[] = [
                            'currency' => strtoupper(trim($curr)),
                            'unit_price' => (float) $request->other_price[$index]
                        ];
                    }
                }
            }

            $otherWholesaleDetails = [];
            if ($request->has('other_wholesale_currency')) {
                foreach ($request->other_wholesale_currency as $index => $curr) {
                    if (!empty($curr)) {
                        $otherWholesaleDetails[] = [
                            'currency' => strtoupper(trim($curr)),
                            'wholesale_details' => $wholesaleDetails
                        ];
                    }
                }
            }

            if ($request->filled('offer_attributes_json')) {
                $offerAttributes = json_decode($request->offer_attributes_json, true) ?? [];
            } else {
                $offerAttributes = is_string($offer->offer_attributes) ? json_decode($offer->offer_attributes, true) : ($offer->offer_attributes ?? []);
            }

            if ($request->filled('delivery_method_ids_json')) {
                $deliveryMethodIds = json_decode($request->delivery_method_ids_json, true) ?? [];
            } else {
                $deliveryMethodIds = is_string($offer->delivery_method_ids) ? json_decode($offer->delivery_method_ids, true) : ($offer->delivery_method_ids ?? []);
            }

            // Determine if this is a local-only save (no attributes, only local fields changing)
            $hasAttributes = !empty($offerAttributes);
            $changingOnlyLocalFields = $this->isLocalOnlyChange($request, $offer);

            // If no attributes and not a local-only change, refuse to guess
            if (!$hasAttributes && !$changingOnlyLocalFields) {
                return response()->json([
                    'errors' => ['offer_attributes_json' => [
                        'This offer has no attributes recorded, so there is nothing real to send -- G2G requires '
                        .'different mandatory attributes per category and a made-up value gets refused (or silently '
                        .'wrong) depending on the category. Re-run the product sync for this offer instead of editing '
                        .'it manually; that is what resolves the correct attributes from G2G directly.',
                    ]],
                ], 422);
            }

            // If we have attributes, push to G2G as before
            if ($hasAttributes) {
                return $this->updateAndPushToG2G($request, $offer, $g2gService, $offerAttributes, $deliveryMethodIds, $salesTerritory, $wholesaleDetails, $otherPricing, $otherWholesaleDetails);
            }

            // Local-only save: update local record, persist price override, skip G2G call
            return $this->updateLocalOnly($request, $offer, $salesTerritory, $wholesaleDetails, $otherPricing, $otherWholesaleDetails);

        } catch (\Throwable $e) {
            Log::error("Manual G2G Offer Update Error: " . $e->getMessage());
            return response()->json([
                'message' => 'G2G Marketplace Connection Refused: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Check if the request is changing only fields that can be saved locally
     * without a G2G push (price, qty, territory, wholesale, etc.).
     */
    private function isLocalOnlyChange(Request $request, G2GOffer $offer): bool
    {
        // Compare the incoming request with the current offer for fields that
        // require G2G push vs fields that are purely local
        $pushRequiredFields = [
            'offer_title' => 'offer_title',
            'description' => 'description',
            'currency' => 'currency',
            'delivery_method_ids_json' => 'delivery_method_ids',
            'offer_attributes_json' => 'offer_attributes',
        ];

        // Fields that contain JSON and need decoding for comparison
        $jsonFields = [
            'delivery_method_ids_json',
            'offer_attributes_json',
        ];

        foreach ($pushRequiredFields as $requestField => $modelField) {
            $incoming = $request->input($requestField);
            if ($incoming === null) {
                continue;
            }

            $current = $offer->getAttribute($modelField);

            if (in_array($requestField, $jsonFields, true)) {
                if (is_string($incoming)) {
                    $incoming = json_decode($incoming, true) ?? [];
                    $incoming = $this->normalizeArrayValues($incoming);
                }
                if (is_string($current)) {
                    $current = json_decode($current, true) ?? [];
                    $current = $this->normalizeArrayValues($current);
                }
            } else {
                // For string fields, normalize whitespace before comparing
                if (is_string($incoming)) {
                    $incoming = $this->normalizeString($incoming);
                }
                if (is_string($current)) {
                    $current = $this->normalizeString($current);
                }
            }

            if ($incoming !== $current) {
                return false;
            }
        }

        // If the territory, wholesale, or other pricing settings changed, those
        // are pushed to G2G and not purely local changes.
        $localOnlyFields = [
            'sales_territory_settings',
            'wholesale_details',
            'other_pricing',
            'other_wholesale_details',
        ];

        foreach ($localOnlyFields as $field) {
            $incoming = $request->input($field);
            if ($incoming === null) {
                continue;
            }

            $current = $offer->getAttribute($field);
            if (!empty($incoming) && !empty($current) && $incoming !== $current) {
                return false;
            }
        }

        return true;
    }

    /** Normalize string for comparison: trim and convert \r\n to \n. */
    private function normalizeString(string $value): string
    {
        return trim(str_replace("\r\n", "\n", $value));
    }

    /** Normalize array values for comparison: trim strings, convert \r\n to \n. */
    private function normalizeArrayValues(array $values): array
    {
        $normalized = [];
        foreach ($values as $item) {
            if (is_string($item)) {
                $normalized[] = $this->normalizeString($item);
            } else {
                $normalized[] = $item;
            }
        }
        return $normalized;
    }

    /**
     * Push the offer to G2G and update local record.
     */
    private function updateAndPushToG2G(
        Request $request,
        G2GOffer $offer,
        G2GService $g2gService,
        array $offerAttributes,
        array $deliveryMethodIds,
        array $salesTerritory,
        array $wholesaleDetails,
        array $otherPricing,
        array $otherWholesaleDetails
    ) {
        $payload = [
            'product_id' => (string) $offer->product_id,
            'offer_title' => $request->offer_title,
            'description' => $request->description,
            'unit_price' => (float) $request->unit_price,
            'api_qty' => (int) $request->api_qty,
            'min_qty' => (int) $request->min_qty,
            'low_stock_alert_qty' => (int) $request->low_stock_alert_qty,
            'offer_attributes' => $offerAttributes,
            'sales_territory_settings' => $salesTerritory,
            'delivery_method_ids' => $deliveryMethodIds,
        ];

        if (!empty($wholesaleDetails)) {
            $payload['wholesale_details'] = $wholesaleDetails;
        }
        if (!empty($otherPricing)) {
            $payload['other_pricing'] = $otherPricing;
        }
        if (!empty($otherWholesaleDetails)) {
            $payload['other_wholesale_details'] = $otherWholesaleDetails;
        }

        $isNewOffer = empty($offer->offer_id);
        if ($isNewOffer) {
            $payload['currency'] = strtoupper($request->currency);
        }

        $targetOfferId = $offer->offer_id;

        try {
            $response = $g2gService->upsertOffer($payload, $targetOfferId);
            $returnedOfferId = $response['payload']['offer_id'] ?? $targetOfferId;
        } catch (\Throwable $apiException) {
            $errorMessage = $apiException->getMessage();

            if (str_contains($errorMessage, 'description field may not be null')) {
                return response()->json([
                    'errors' => ['description' => ['G2G API Validation: Description field is required and cannot be empty.']]
                ], 422);
            }

            if (str_contains($errorMessage, 'invalid wholesale_details') || str_contains($errorMessage, 'must be lesser than previous')) {
                return response()->json([
                    'errors' => ['wholesale_price.1' => ['G2G API Validation: Tier 2 unit_price must be lesser than Tier 1 unit_price.']]
                ], 422);
            }

            if ($isNewOffer && str_contains($errorMessage, 'already exist. Offer ID:')) {
                preg_match('/Offer ID:\s*(G[A-Z0-9]+)/i', $errorMessage, $matches);
                if (!empty($matches[1])) {
                    $foundLiveOfferId = trim($matches[1]);
                    if (isset($payload['currency'])) {
                        unset($payload['currency']);
                    }
                    $response = $g2gService->upsertOffer($payload, $foundLiveOfferId);
                    $returnedOfferId = $response['payload']['offer_id'] ?? $foundLiveOfferId;
                } else {
                    throw $apiException;
                }
            } else {
                throw $apiException;
            }
        }

        if (!$returnedOfferId) {
            throw new \Exception("Failed to retrieve a valid Offer ID from G2G API response.");
        }

        $offer->update([
            'offer_id' => $returnedOfferId,
            'offer_title' => $request->offer_title,
            'description' => $request->description,
            'currency' => $request->currency,
            'unit_price' => $request->unit_price,
            'available_qty' => $request->api_qty,
            'api_qty' => $request->api_qty,
            'min_qty' => $request->min_qty,
            'low_stock_alert_qty' => $request->low_stock_alert_qty,
            'sales_territory_settings' => $salesTerritory,
            'wholesale_details' => $wholesaleDetails,
            'other_pricing' => $otherPricing,
            'other_wholesale_details' => $otherWholesaleDetails,
            'offer_attributes' => $offerAttributes,
            'delivery_method_ids' => $deliveryMethodIds
        ]);

        $this->persistManualPriceOverride($offer, (float) $request->unit_price, (string) $request->currency);

        return response()->json([
            'status' => true,
            'message' => 'Offer has been successfully updated and synced live on G2G Market.',
            'redirect' => route('admin.g2g.offers.index')
        ]);
    }

    /**
     * Update local offer record and persist price override, without calling G2G.
     */
    private function updateLocalOnly(
        Request $request,
        G2GOffer $offer,
        array $salesTerritory,
        array $wholesaleDetails,
        array $otherPricing,
        array $otherWholesaleDetails
    ) {
        // Refuse if offer_id is empty - can't persist override or identify the offer
        if (empty($offer->offer_id)) {
            \Log::debug('[updateLocalOnly] Empty offer_id detected');
            return response()->json([
                'errors' => ['base' => ['Cannot save locally: offer_id is empty. Re-run the product sync to establish the G2G offer ID.']]
            ], 422);
        }

        // Resolve product mapping to persist manual price override
        $mapping = \App\Models\G2GProductMapping::where('g2g_offer_id', $offer->offer_id)->first();

        if ($mapping === null || $mapping->product_id === null) {
            return response()->json([
                'errors' => ['base' => ['Cannot save locally: no product mapping found for this offer. Re-run the product sync to establish the mapping.']]
            ], 422);
        }

        $offer->update([
            'offer_title' => $request->offer_title,
            'description' => $request->description,
            'unit_price' => $request->unit_price,
            'available_qty' => $request->api_qty,
            'api_qty' => $request->api_qty,
            'min_qty' => $request->min_qty,
            'low_stock_alert_qty' => $request->low_stock_alert_qty,
            'sales_territory_settings' => $salesTerritory,
            'wholesale_details' => $wholesaleDetails,
            'other_pricing' => $otherPricing,
            'other_wholesale_details' => $otherWholesaleDetails,
            // Keep existing offer_attributes (empty) and delivery_method_ids
        ]);

        $this->persistManualPriceOverride($offer, (float) $request->unit_price, (string) $request->currency);

        return response()->json([
            'status' => true,
            'message' => 'Saved locally. Attributes are missing, so this change is not live on G2G yet.',
            'local_only' => true,
        ]);
    }

    /**
     * Make a manually-set price durable, scoped to G2G only.
     *
     * Without this, the price just pushed above would be silently overwritten
     * by the next ProcessG2GOffersSync/SyncProductToG2GJob run, which always
     * recalculates from PricingEngine -- the client's own complaint: a manual
     * price edit "needed" here is not a one-off override if it does not
     * survive the next automated sync. Scoped to this one marketplace via
     * MarketplaceProductOverride (see PricingEngine::price(), which checks
     * this before its own global, non-marketplace-scoped override), so
     * setting it here can never change what G2A charges for the same
     * product.
     */
    private function persistManualPriceOverride(G2GOffer $offer, float $unitPrice, string $currency): void
    {
        $mapping = G2GProductMapping::where('g2g_offer_id', $offer->offer_id)->first();

        if ($mapping === null || $mapping->product_id === null) {
            Log::warning('[G2G OFFER] Could not persist a manual price override: no product mapping for offer '.$offer->offer_id);

            return;
        }

        MarketplaceProductOverride::updateOrCreate(
            ['marketplace' => MarketplaceOrder::MARKETPLACE_G2G, 'product_id' => $mapping->product_id],
            [
                'manual_price'          => $unitPrice,
                'manual_price_currency' => strtoupper($currency),
            ]
        );
    }

    public function destroy(G2GOffer $offer)
    {
        try {
            DeleteG2GOfferJob::dispatch($offer->id, $offer->offer_id);

            return response()->json([
                'status' => true,
                'message' => 'Offer deletion process has been started successfully.'
            ]);

        } catch (\Throwable $e) {
            Log::error("Manual G2G Offer Deletion Dispatch Error: " . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to initiate deletion: ' . $e->getMessage()
            ], 500);
        }
    }

    public function bulkDestroy(Request $request)
    {
        $validated = $request->validate([
            'offer_ids'   => ['required', 'array', 'min:1', 'max:'.self::BULK_DELETE_LIMIT],
            'offer_ids.*' => ['integer', 'exists:marketplace_offers,id'],
        ]);

        $offers = G2GOffer::whereIn('id', array_values(array_unique($validated['offer_ids'])))->get();

        foreach ($offers as $offer) {
            try {
                DeleteG2GOfferJob::dispatch($offer->id, $offer->offer_id);
            } catch (\Throwable $e) {
                Log::error("Bulk G2G Offer Deletion Dispatch Error for offer {$offer->id}: " . $e->getMessage());
            }
        }

        return response()->json([
            'status' => true,
            'message' => count($offers) . ' offer(s) deletion process has been started successfully.'
        ]);
    }

    public function importOffers()
    {
        $running = SyncLog::where('provider', 'g2g')
            ->where('entity', 'offer_sync')
            ->where('status', 'running')
            ->exists();

        if ($running) {
            return response()->json(['status' => false, 'message' => 'Offers sync is already running.'], 400);
        }

        ProcessG2GOffersSync::dispatch();

        return response()->json(['status' => true, 'message' => 'Offers synchronization started in background.']);
    }

    public function stopImportOffers()
    {
        $log = SyncLog::where('provider', 'g2g')
            ->where('entity', 'offer_sync')
            ->where('status', 'running')
            ->latest()
            ->first();

        if (!$log) {
            return response()->json(['status' => false, 'message' => 'No active offers sync process found.'], 400);
        }

        $log->update([
            'stop_requested' => true,
            'status' => 'stopped',
            'completed_at' => now()
        ]);

        return response()->json(['status' => true, 'message' => 'Offers sync stop command sent successfully.']);
    }

    /**
     * Fetch missing G2G attributes for this offer and store them locally.
     *
     * Does NOT push to G2G. The normal Save button does the push.
     * Respects locked attributes (MarketplaceProductOverride).
     * Rate-limited to one fetch per minute per offer.
     * Does not overwrite existing attributes unless force=true is sent.
     */
    public function fetchAttributes(Request $request, G2GOffer $offer, G2GService $g2gService): \Illuminate\Http\JsonResponse
    {
        // Per-offer cooldown: one fetch per minute (check FIRST)
        $cooldownKey = 'g2g:offer:fetch-attributes:' . $offer->id;
        if (Cache::has($cooldownKey)) {
            return response()->json([
                'status' => false,
                'message' => 'Please wait a minute before fetching attributes for this offer again.',
            ], 429);
        }

        // Check existing attributes - treat JSON string and array the same way update() does
        $existingAttributes = is_string($offer->offer_attributes)
            ? json_decode($offer->offer_attributes, true)
            : ($offer->offer_attributes ?? []);

        $force = $request->boolean('force');
        if (! empty($existingAttributes) && ! $force) {
            return response()->json([
                'status' => false,
                'message' => 'This offer already has attributes. Resend with force=true to overwrite them.',
            ], 422);
        }

        // Find mapping: prefer by g2g_offer_id (offer_id on G2G), fallback by G2G product_id
        $mapping = G2GProductMapping::where('g2g_offer_id', $offer->offer_id)->first();
        if (! $mapping) {
            $mapping = G2GProductMapping::where('g2g_product_id', $offer->product_id)->first();
        }

        if (! $mapping || ! $mapping->g2g_product_id) {
            return response()->json([
                'status' => false,
                'message' => 'No G2G product mapping found for this offer. Run product sync first.',
            ], 422);
        }

        // Get the local Product from mapping
        $product = $mapping->product;

        if (! $product) {
            return response()->json([
                'status' => false,
                'message' => 'Mapping has no associated local product.',
            ], 422);
        }

        // Set cooldown key BEFORE calling G2G (released on validation refusals above)
        Cache::put($cooldownKey, true, now()->addMinute());

        try {
            // Fetch attributes from G2G (priority: true for user-initiated fetch)
            $liveAttributesResponse = $g2gService->productAttributes($mapping->g2g_product_id, priority: true);

            // Load override for locked attributes
            $override = MarketplaceProductOverride::forMarketplace(MarketplaceOrder::MARKETPLACE_G2G)
                ->where('product_id', $product->id)
                ->first();

            // Resolve attributes WITHOUT updating G2GProductMapping (updateMapping = false)
            $job = new SyncProductToG2GJob($product);
            $offerAttributes = $job->resolveAttributesForFetch(
                $liveAttributesResponse,
                $mapping->g2g_product_id,
                $product,
                $override
            );

            // Save to offer locally (no push)
            $offer->update(['offer_attributes' => $offerAttributes]);

            return response()->json([
                'status' => true,
                'attributes' => $offerAttributes,
                'message' => 'Attributes fetched. Not yet pushed to G2G.',
            ]);

        } catch (AttributeUnresolvedException $e) {
            $reviewUrl = route('admin.match.reviews.index');
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() . ' Resolve it on the <a href="' . $reviewUrl . '" target="_blank">Match Reviews</a> screen.',
            ], 422);
        } catch (\Throwable $e) {
            Log::error("Fetch attributes error for offer {$offer->id}: " . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'G2G Marketplace Connection Refused: ' . $e->getMessage()
            ], 500);
        }
    }
}