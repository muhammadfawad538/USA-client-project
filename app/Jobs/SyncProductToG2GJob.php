<?php

namespace App\Jobs;

use App\Events\SingleProductSyncEvent;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GOffer;
use App\Models\MarketplaceMatchReview;
use App\Models\G2GProduct;
use App\Models\G2GProductAttribute;
use App\Models\G2GProductAttributeGroup;
use App\Models\G2GProductAttributeRelation;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SyncLog;
use App\Services\Catalog\StoreCategory;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\Exceptions\AttributeUnresolvedException;
use App\Services\Exceptions\CategoryUnresolvedException;
use App\Services\Exceptions\G2GOfferNotFoundException;
use App\Services\Exceptions\G2GProductNotFoundException;
use App\Services\G2GProductMatcher;
use App\Services\G2GService;
use App\Services\Pricing\PricingEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SyncProductToG2GJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Which marketplace this job lists to. Everything it records is keyed by it. */
    private const MARKETPLACE = \App\Models\MarketplaceOrder::MARKETPLACE_G2G;

    /**
     * Accept a scored category without review at or above this share of shared
     * tokens. Same shape as G2GProductMatcher::CONFIDENT, kept separate because
     * category names are short — two or three shared tokens out of a handful is
     * already strong evidence, so a lower bar than the brand matcher's is fine and
     * a higher one would send almost everything to review needlessly.
     */
    private const CATEGORY_CONFIDENT = 0.5;

    protected Product $product;

    public int $tries = 3;
    public int $backoff = 30;

    /**
     * Same reason as the catalogue sync: a throttle release burns an attempt, so a
     * three-attempt cap would fail a perfectly good product that merely arrived
     * during a busy minute. The deadline bounds it instead.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function __construct(Product $product)
    {
        // A manual, single-product push. Its own queue keeps it from waiting behind
        // a large background catalogue sync -- see g2g-bulk on the metadata jobs.
        $this->onQueue('g2g-priority');

        $this->product = $product;
    }

    public function handle(G2GService $g2gService): void
    {
        // Listing on G2G is per product and per marketplace, never implied.
        //
        // The client's requirement (6 Aug) is that G2G and G2A behave independently:
        // syncing a product to one must not push it to the other. G2A in particular
        // charges for every offer created, so a catalogue-wide broadcast would cost
        // money before a single sale. Enabling one marketplace says nothing about
        // the other, and neither is on by default.
        /*
         * A pre-order is not listed on a marketplace.
         *
         * The buyer there expects a key immediately, and selling one that does not
         * exist yet is a dispute rather than a sale. Pre-orders are the storefront's,
         * where the release date is on the page and the customer is choosing to wait.
         */
        if ($this->product->is_preorder) {
            Log::info(sprintf('[G2G SYNC] "%s" is a pre-order and is not listed on marketplaces.', $this->product->name));

            return;
        }

        $enableLiveApi = MarketplaceListing::allows($this->product->id, MarketplaceListing::MARKETPLACE_G2G);

        if (! $enableLiveApi) {
            Log::info(sprintf(
                '[G2G SYNC] "%s" is not enabled for G2G listing; prices updated locally only.',
                $this->product->name
            ));
        }

        event(new SingleProductSyncEvent($this->product->id, 'running', 'Initializing product sync...'));

        $syncLog = SyncLog::create([
            'provider'   => 'g2g',
            'type'       => 'export',
            'entity'     => 'single_product_sync',
            'status'     => 'running',
            'started_at' => now(),
            'payload'    => ['product_id' => $this->product->id, 'product_name' => $this->product->name],
        ]);

        $product = $this->product->load(['g2gMapping']);
        $mapping = $product->g2gMapping ?? G2GProductMapping::firstOrCreate(['product_id' => $product->id]);

        try {
            $pricing = $this->calculatePricing($product, $mapping);

            $finalG2GPrice     = $pricing['final_g2g_price'];
            $originalPrice     = $pricing['original_price'];
            $markupPercentage  = $pricing['markup_percentage'];
            $profitAmount      = $pricing['profit_amount'];
            $listCurrency      = $pricing['currency'] ?? $product->face_value_currency ?? 'USD';
            $faceValueCurrency = $product->face_value_currency ?? 'USD';

            $g2gProductId = $mapping->g2g_product_id ?? null;
            $categoryId   = $mapping->g2g_category_id ?? null;
            $serviceId    = null;
            $brandId      = null;

            // A manual mapping always wins, and must win immediately. It used to be
            // consulted only inside resolveG2GProduct(), which ran after the category
            // guess below -- so a product whose category could not be guessed at all
            // threw before an operator's fix in Match Review ever got a chance to
            // apply, and the mapping looked like it "wouldn't stick" on every retry.
            $override = MarketplaceProductOverride::forMarketplace(self::MARKETPLACE)
                ->where('product_id', $product->id)
                ->first();

            if (! $g2gProductId && $override) {
                Log::info("[MATCH] Manual override for \"{$product->name}\" -> {$override->g2g_product_id}");

                $g2gProductId = $override->g2g_product_id;

                $existingG2GProduct = G2GProduct::where('product_id', $g2gProductId)->first();
                $categoryId = $existingG2GProduct->category_id ?? $categoryId;
                $serviceId  = $existingG2GProduct->service_id ?? null;
                $brandId    = $existingG2GProduct->brand_id ?? null;

                $this->clearReview($product);
            }

            if (! $g2gProductId) {
                ['category_id' => $categoryId, 'service_id' => $serviceId, 'brand_id' => $brandId]
                    = $this->resolveBrandAndCategory($product);
            } else {
                Log::info("Using existing G2G Product ID from Mapping: {$g2gProductId}");
            }

            $returnedOfferId = $mapping->g2g_offer_id;

            if ($enableLiveApi) {
                // Whether this run started from a mapping's cached id rather than a
                // fresh match just now. Only a cached id is a candidate for the
                // "stale, re-match once" recovery below -- a freshly resolved id
                // that G2G still rejects is a different problem, not staleness, and
                // retrying it would just repeat the same failure.
                $usedCachedProductId = (bool) $g2gProductId;

                if (! $g2gProductId) {
                    $g2gProductId = $this->lookupG2GProductId($g2gService, $product, $serviceId, $categoryId, $brandId);
                }

                if (! $g2gProductId) {
                    // resolveG2GProduct() has already queued this product for review
                    // with the reason it declined, so the message here just points at
                    // that queue rather than repeating the detail.
                    throw new \Exception("No confident product match found on G2G for '{$product->name}'. Queued for manual review.");
                }

                try {
                    [$returnedOfferId, $apiQty] = $this->pushG2GOffer(
                        $g2gService, $product, $mapping, $g2gProductId, $finalG2GPrice, $listCurrency
                    );
                } catch (G2GOfferNotFoundException $e) {
                    Log::warning(sprintf(
                        '[G2G SYNC] "%s": cached G2G offer id "%s" is stale (%s). Clearing it and creating a new offer.',
                        $product->name,
                        $mapping->g2g_offer_id,
                        $e->getMessage()
                    ));

                    // Only the offer id is bad -- productAttributes() already
                    // returned 200 for this g2g_product_id inside pushG2GOffer()
                    // above, so there is nothing to re-match. Clearing it is what
                    // makes upsertOffer() POST a new offer instead of PATCHing the
                    // dead one.
                    //
                    // Both the model and the local variable, same reason as the
                    // product-id recovery below: $returnedOfferId was already set
                    // from the mapping's old value before this block ran, so if
                    // the retry also fails, the generic catch's
                    // `$returnedOfferId ?? $mapping->g2g_offer_id` fallback must
                    // not resolve back to this same dead id.
                    $mapping->g2g_offer_id = null;
                    $mapping->save();
                    $returnedOfferId = null;

                    // One retry only, same as the product-id recovery below -- no
                    // nested try, so a second failure here propagates straight to
                    // handle()'s outer catches rather than looping.
                    [$returnedOfferId, $apiQty] = $this->pushG2GOffer(
                        $g2gService, $product, $mapping, $g2gProductId, $finalG2GPrice, $listCurrency
                    );
                } catch (G2GProductNotFoundException $e) {
                    if (! $usedCachedProductId) {
                        throw $e;
                    }

                    Log::warning(sprintf(
                        '[G2G SYNC] "%s": cached G2G product id "%s" is stale (%s). Clearing it and re-matching once.',
                        $product->name,
                        $g2gProductId,
                        $e->getMessage()
                    ));

                    // Clear it now, not only in the final mapping update below -- if
                    // the re-match or the retry also fails, the generic catch block
                    // must not fall back to this same dead id via `?? $mapping->...`.
                    $mapping->g2g_product_id = null;
                    $mapping->save();
                    $g2gProductId = null;

                    ['category_id' => $categoryId, 'service_id' => $serviceId, 'brand_id' => $brandId]
                        = $this->resolveBrandAndCategory($product);

                    $g2gProductId = $this->lookupG2GProductId($g2gService, $product, $serviceId, $categoryId, $brandId);

                    if (! $g2gProductId) {
                        throw new \Exception(
                            "The previous G2G listing for '{$product->name}' no longer exists on G2G, and no confident replacement match was found. Queued for manual review."
                        );
                    }

                    // One retry only. If this also throws, it propagates to the
                    // outer catch below same as any other failure -- no further
                    // recovery attempt, so this cannot loop.
                    [$returnedOfferId, $apiQty] = $this->pushG2GOffer(
                        $g2gService, $product, $mapping, $g2gProductId, $finalG2GPrice, $listCurrency
                    );
                }

                $this->persistLocalOffer(
                    $product,
                    $g2gProductId,
                    (string) $returnedOfferId,
                    (float) $finalG2GPrice,
                    strtoupper($listCurrency),
                    $apiQty,
                    $serviceId,
                    $brandId
                );
            } else {
                $returnedOfferId = $mapping->g2g_offer_id ?? null; 
            }

            DB::transaction(function () use ($product, $mapping, $syncLog, $g2gProductId, $categoryId, $returnedOfferId, $finalG2GPrice, $faceValueCurrency, $originalPrice, $markupPercentage, $profitAmount, $enableLiveApi) {
                $mapping->update([
                    'g2g_product_id'                   => $g2gProductId ?? $mapping->g2g_product_id,
                    'g2g_category_id'                  => $categoryId ?? $mapping->g2g_category_id,
                    'g2g_offer_id'                     => $returnedOfferId,
                    'supplier_cost'                    => number_format($finalG2GPrice, 2, '.', ''),
                    'face_value_currency'              => $product->face_value_currency,
                    'face_value_amount'                => $product->face_value_amount,
                    'price_amount'                     => $product->price_amount,
                    'price_amount_in_payment_currency' => $product->price_amount_in_payment_currency,
                    'markup_percentage_stored'         => (string) $markupPercentage,
                    'profit_margin'                    => number_format($profitAmount, 2, '.', ''),
                    'status'                           => 'synced',
                    'error'                            => null,
                ]);

                $syncLog->update([
                    'status'       => 'success',
                    'completed_at' => now(),
                    'message'      => $enableLiveApi 
                                        ? "Live API Sync Success! Offer ID: {$returnedOfferId}" 
                                        : "Local DB Updated! Final G2G Price: {$finalG2GPrice} | Profit: {$profitAmount}",
                ]);
            });

            $extraDetails = [
                'original_price'  => number_format($originalPrice, 2, '.', ''),
                'g2g_final_price' => number_format($finalG2GPrice, 2, '.', ''),
                'profit'          => number_format($profitAmount, 2, '.', ''),
                'markup_percent'  => (string) $markupPercentage,
            ];

            event(new SingleProductSyncEvent($product->id, 'success', "{$product->name} local sync completed successfully!", $extraDetails));

        } catch (AttributeUnresolvedException $e) {
            // Not a failure to fix in code. The marketplace needs an attribute
            // nobody can decide from the product alone, so it goes to the queue
            // where a person can pin it, rather than being published as a guess.
            Log::warning(sprintf('[G2G SYNC] "%s" needs a listing attribute set by hand: %s', $product->name, $e->getMessage()));

            $this->queueAttributeReview($product, $e);

            $mapping->update([
                'g2g_product_id'  => $g2gProductId ?? $mapping->g2g_product_id,
                'g2g_category_id' => $categoryId ?? $mapping->g2g_category_id,
                'status'          => 'needs_review',
                'error'           => Str::limit($e->getMessage(), 250),
            ]);

            $syncLog->update([
                'status'       => 'skipped',
                'completed_at' => now(),
                'message'      => 'Held for manual attribute selection. Nothing was listed.',
            ]);

            event(new SingleProductSyncEvent($product->id, 'warning', $e->getMessage()));

            return;
        } catch (CategoryUnresolvedException $e) {
            // Same reasoning as AttributeUnresolvedException: a category guessed on
            // a weak signal is how a top-up ends up filed under Gift Cards or the
            // reverse. Route it to the same review queue instead of listing it under
            // whatever scored highest, however low that was.
            Log::warning(sprintf('[G2G SYNC] "%s" needs a category set by hand: %s', $product->name, $e->getMessage()));

            $this->queueCategoryReview($product, $e);

            $mapping->update([
                'status' => 'needs_review',
                'error'  => Str::limit($e->getMessage(), 250),
            ]);

            $syncLog->update([
                'status'       => 'skipped',
                'completed_at' => now(),
                'message'      => 'Held for manual category selection. Nothing was listed.',
            ]);

            event(new SingleProductSyncEvent($product->id, 'warning', $e->getMessage()));

            return;
        } catch (ApiRateLimitException $e) {
            // Being throttled is not a failure, it is back-pressure.
            //
            // Marking the product failed here would leave the catalogue looking
            // broken after a large listing run, and the next run would treat a
            // perfectly good product as needing repair. Put the job back on the
            // queue for after the minute rolls over instead — this is what makes a
            // 50k listing run resumable rather than a wall of false failures.
            Log::info(sprintf(
                '[G2G SYNC] Throttled while listing "%s"; retrying in %ds.',
                $this->product->name,
                $e->retryAfterSeconds
            ));

            $syncLog->update([
                'status'       => 'skipped',
                'completed_at' => now(),
                'message'      => 'Held back by the G2G rate limit and queued to retry. Nothing was changed.',
            ]);

            $this->release($e->retryAfterSeconds);

            return;
        } catch (\Throwable $e) {
            // Keep whatever was resolved before the failure.
            //
            // The G2G product id is worked out early in this job but used to be
            // thrown away here, so a product that matched successfully and then
            // failed at the *offer* stage ended the run with g2g_product_id still
            // null — and G2GWebhookController looks the mapping up by exactly that
            // column, so the order could never be fulfilled. 143 of 144 rows in the
            // production table were left in that state.
            //
            // Dropping g2g_offer_id made it self-perpetuating: with no offer id on
            // record the next run tried to create the offer again rather than update
            // it, and G2G rejects that as a duplicate, so it failed the same way
            // forever.
            $mapping->update([
                'g2g_product_id'  => $g2gProductId ?? $mapping->g2g_product_id,
                'g2g_category_id' => $categoryId ?? $mapping->g2g_category_id,
                'g2g_offer_id'    => $returnedOfferId ?? $mapping->g2g_offer_id,
                'status'          => 'failed',
                'error'           => Str::limit($e->getMessage(), 250),
            ]);

            $syncLog->update([
                'status'       => 'failed',
                'completed_at' => now(),
                'message'      => $e->getMessage(),
            ]);

            event(new SingleProductSyncEvent($this->product->id, 'failed', 'Sync Failed: ' . $e->getMessage()));
            $this->fail($e);
        }
    }

    /**
     * Laravel's only hook for a job the queue itself gives up on -- tries exhausted,
     * retryUntil() expired, or a worker died mid-reservation and the next pickup found
     * attempts already over the limit. None of those reach handle()'s own try/catch,
     * so without this the product is left exactly as it was before the sync was ever
     * attempted: no SyncLog row, no mapping status, nothing in Match Reviews. Found
     * exactly this way for product 3818 ("7 Days to Die Steam Key GLOBAL") -- a
     * MaxAttemptsExceededException in failed_jobs with zero trace anywhere else.
     */
    public function failed(\Throwable $exception): void
    {
        SyncLog::create([
            'provider'     => 'g2g',
            'type'         => 'export',
            'entity'       => 'single_product_sync',
            'status'       => 'failed',
            'started_at'   => now(),
            'completed_at' => now(),
            'payload'      => ['product_id' => $this->product->id, 'product_name' => $this->product->name],
            'message'      => Str::limit($exception->getMessage(), 250),
        ]);

        G2GProductMapping::updateOrCreate(
            ['product_id' => $this->product->id],
            [
                'status' => 'failed',
                'error'  => Str::limit($exception->getMessage(), 250),
            ]
        );
    }

    /**
     * Resolve the G2G product this local product should be listed against.
     *
     * Replaces matchG2GProductSmart(), which compared only the first word of the
     * name, ignored the region entirely, and — when nothing matched — returned
     * $g2gProductList[0]. That last line is what produced listings pointing at the
     * wrong region or the wrong item: a guess presented as a match.
     *
     * Order is deliberate. A manual override always wins, then the scored matcher,
     * and if that is not confident the product goes to the review queue and nothing
     * is listed. Not listing a product costs a sale; listing the wrong one costs a
     * refund, a rating hit, and the customer.
     */
    /**
     * Overlay the attributes an operator pinned by hand.
     *
     * Whatever the match resolved, a locked attribute wins. The reason someone set
     * one is that the automatic answer was wrong, so letting the resolved value
     * survive would quietly undo their decision on the next sync — and they would
     * have no way of telling, because the listing would simply look wrong again.
     *
     * Unlocked attributes are left alone so the live catalogue entry still supplies
     * everything nobody has expressed an opinion about.
     */
    private function applyLocks(array $candidate, MarketplaceProductOverride $override): array
    {
        $locks = $override->lockedAttributes();

        if ($locks === []) {
            return $candidate;
        }

        Log::info(sprintf(
            '[MATCH] Applying %d locked attribute(s) from the manual mapping: %s.',
            count($locks),
            implode(', ', array_keys($locks))
        ));

        return $candidate + ['locked' => $locks];
    }

    /**
     * Brand + category resolution for a product with no G2G product id yet.
     *
     * Extracted so the stale-id recovery in handle() can re-run exactly this step
     * rather than duplicating it -- it used to be inline only where a mapping had
     * never been matched before.
     *
     * @throws CategoryUnresolvedException
     */
    private function resolveBrandAndCategory(Product $product): array
    {
        $brandId = null;
        $matchedBrand = G2GBrand::where('brand_name', 'LIKE', '%' . $product->brand_slug . '%')->first();
        if ($matchedBrand) {
            $brandId = $matchedBrand->brand_id;
        }

        $categoryMatch = $this->resolveG2GCategory($product);

        if (! $categoryMatch['confident']) {
            throw new CategoryUnresolvedException(
                $product->category,
                $categoryMatch['category']?->category_name,
                $categoryMatch['score']
            );
        }

        return [
            'category_id' => $categoryMatch['category']->category_id,
            'service_id'  => $categoryMatch['category']->service_id,
            'brand_id'    => $brandId,
        ];
    }

    /**
     * Walk G2G's catalog (service+brand, then brand+category, then category alone)
     * and score the candidates through the matcher. Extracted for the same reason
     * as resolveBrandAndCategory(): the stale-id recovery in handle() needs to run
     * this exact lookup a second time, against a mapping that just had its dead id
     * cleared, rather than duplicating the three-tier query fallback.
     */
    private function lookupG2GProductId(
        G2GService $g2gService,
        Product $product,
        ?string $serviceId,
        ?string $categoryId,
        ?string $brandId
    ): ?string {
        $queryServiceId  = $serviceId ?? '';
        $queryCategoryId = $categoryId ?? '';
        $queryBrandId    = $brandId ?? '';
        $g2gProductsResponse = null;

        if (! empty($queryServiceId) && ! empty($queryBrandId)) {
            $g2gProductsResponse = $g2gService->products($queryServiceId, $queryBrandId, '', priority: true);
        }

        if (empty($g2gProductsResponse['payload']['product_list']) && ! empty($queryCategoryId) && ! empty($queryBrandId)) {
            $g2gProductsResponse = $g2gService->products('', $queryBrandId, $queryCategoryId, priority: true);
        }

        if (empty($g2gProductsResponse['payload']['product_list']) && ! empty($queryCategoryId)) {
            $g2gProductsResponse = $g2gService->products('', '', $queryCategoryId, priority: true);
        }

        $productList = $g2gProductsResponse['payload']['product_list'] ?? [];

        $selectedProd = $this->resolveG2GProduct($product, $productList);

        if (! $selectedProd) {
            return null;
        }

        $g2gProductId = $selectedProd['product_id'] ?? null;

        G2GProduct::updateOrCreate(
            ['product_id' => $g2gProductId],
            [
                'service_id'   => $serviceId,
                'brand_id'     => $brandId,
                'category_id'  => $categoryId,
                'product_name' => $selectedProd['product_name'] ?? 'Unknown Product',
            ]
        );

        return $g2gProductId;
    }

    /**
     * Fetch live attributes for $g2gProductId and upsert the G2G offer.
     *
     * Extracted so handle() can call it a second time, against a freshly matched
     * product id, after catching a G2GProductNotFoundException on the first
     * attempt -- without duplicating the attribute-fetch/payload-build/upsert
     * sequence for that retry.
     *
     * @return array{0: string, 1: int} [$returnedOfferId, $apiQty]
     *
     * @throws G2GProductNotFoundException when $g2gProductId no longer exists on G2G.
     */
    private function pushG2GOffer(
        G2GService $g2gService,
        Product $product,
        G2GProductMapping $mapping,
        string $g2gProductId,
        float $finalG2GPrice,
        string $listCurrency
    ): array {
        $liveAttributesResponse = $g2gService->productAttributes($g2gProductId, priority: true);
        $offerAttributes = $this->buildAndStoreOfferAttributes(
            $liveAttributesResponse,
            $g2gProductId,
            $product,
            MarketplaceProductOverride::forMarketplace(self::MARKETPLACE)
                ->where('product_id', $product->id)
                ->first()
        );

        // The quantity actually advertised to G2G, sourced from the supplier
        // offer a purchase would use -- same reasoning as sourcedCost(): the
        // stored product flags go stale, the live offer is the truth. `100`
        // is a stand-in only for a supplier that reports availability as a
        // yes/no (codes generated on demand) rather than a countable number.
        $bestOffer = $product->bestOffer();
        $apiQty = match (true) {
            $bestOffer === null                 => 0,
            $bestOffer->stock_quantity !== null  => max(0, $bestOffer->stock_quantity),
            default                              => 100,
        };

        $payload = [
            'product_id'               => (string) trim($g2gProductId),
            'offer_attributes'         => $offerAttributes,
            'unit_price'               => (float) $finalG2GPrice,
            'min_qty'                  => 1,
            'api_qty'                  => $apiQty,
            'low_stock_alert_qty'      => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'delivery_method_ids'      => $this->extractDeliveryMethods($liveAttributesResponse),
        ];

        if (empty($mapping->g2g_offer_id)) {
            $payload['currency'] = strtoupper($listCurrency);
        }

        try {
            $response = $g2gService->upsertOffer($payload, $mapping->g2g_offer_id, priority: true);
        } catch (G2GOfferNotFoundException $e) {
            // upsertOffer() already distinguishes a dead offer id from a dead
            // product id -- nothing to translate here, just let handle() see it
            // as what it is instead of it falling into the generic catch below.
            throw $e;
        } catch (\Exception $e) {
            // Everything else that isn't a stale offer id: a 404 here is a stale
            // product id (or a bad reference elsewhere in the payload), so it
            // needs to reach handle()'s product-id recovery catch the same way.
            if (str_contains($e->getMessage(), '(Status: 404)')) {
                throw new G2GProductNotFoundException($g2gProductId);
            }

            throw $e;
        }

        if (! isset($response['payload']['offer_id'])) {
            throw new \Exception('Invalid API response structure during offer upsert: ' . json_encode($response));
        }

        return [$response['payload']['offer_id'], $apiQty];
    }

    private function resolveG2GProduct(Product $product, array $candidates): ?array
    {
        $override = MarketplaceProductOverride::forMarketplace(self::MARKETPLACE)
            ->where('product_id', $product->id)
            ->first();

        if ($override) {
            Log::info("[MATCH] Manual override for '{$product->name}' -> {$override->g2g_product_id}");
            $this->clearReview($product);

            // Prefer the live entry so downstream code sees current catalog fields,
            // but honour the override even when the candidate list lacks it — that
            // absence is often exactly why an operator pinned it by hand. On G2G it
            // is the usual case rather than the exception: brands past the
            // thousand-per-service listing cap never appear as candidates at all.
            foreach ($candidates as $candidate) {
                if (($candidate['product_id'] ?? null) === $override->g2g_product_id) {
                    return $this->applyLocks($candidate, $override);
                }
            }

            return $this->applyLocks([
                'product_id'   => $override->g2g_product_id,
                'product_name' => $override->g2g_product_name ?? 'Manual override',
            ], $override);
        }

        $result = app(G2GProductMatcher::class)->match($product, $candidates);

        if ($result['product'] && $result['confident']) {
            Log::info("[MATCH] {$product->name}: {$result['reason']}");
            $this->clearReview($product);

            return $result['product'];
        }

        $this->queueForReview($product, $result, count($candidates));

        return null;
    }

    /**
     * Record an unmatched product so it can be reviewed and mapped by hand, rather
     * than disappearing into a failed sync log.
     */
    private function queueForReview(Product $product, array $result, int $candidateCount): void
    {
        $best = $result['product'];

        Log::warning("[MATCH REVIEW] {$product->name}: {$result['reason']}");

        MarketplaceMatchReview::updateOrCreate(
            // Keyed per marketplace: the same product can be mapped on G2G and still
            // be waiting on G2A, and one shared row would hide that.
            ['marketplace' => self::MARKETPLACE, 'product_id' => $product->id],
            [
                'product_name'        => $product->name,
                'parsed_brand'        => $result['parsed']['brand'] ?? null,
                'parsed_region'       => $result['parsed']['region'] ?? null,
                'best_score'          => $result['score'],
                'best_candidate_id'   => $best['product_id'] ?? null,
                'best_candidate_name' => $best['product_name'] ?? null,
                'runner_up_name'      => $result['runner_up']['product_name'] ?? null,
                'candidate_count'     => $candidateCount,
                'reason'              => $result['reason'],
                'status'              => MarketplaceMatchReview::STATUS_PENDING,
            ]
        );
    }

    private function clearReview(Product $product): void
    {
        MarketplaceMatchReview::forMarketplace(self::MARKETPLACE)
            ->where('product_id', $product->id)
            ->update(['status' => MarketplaceMatchReview::STATUS_RESOLVED]);
    }

    /**
     * Work out this product's G2G price.
     *
     * The calculation moved into PricingEngine so it can be tested on its own and
     * shared with G2A later. The tier model is unchanged — what the engine adds is
     * the handling this version was missing: discounts that fell between tiers,
     * products costing more than their face value, a minimum margin floor, and
     * profit measured after marketplace commission rather than before it.
     */
    private function calculatePricing(Product $product, $mapping): array
    {
        $pricing = app(PricingEngine::class)->price($product, [
            'supplier_key' => 'relograde',
            'marketplace'  => 'g2g',
        ]);

        if (! $pricing->shouldList) {
            // Priced, but not fit to publish — negative tier held for review, or the
            // sale would not clear a profit after fees. Refusing here is deliberate:
            // listing at a loss is worse than not listing.
            throw new \Exception(sprintf(
                'Pricing held "%s" back from listing: %s',
                $product->name,
                implode(' ', $pricing->notes)
            ));
        }

        return [
            'final_g2g_price'   => $pricing->listPrice,
            'original_price'    => $pricing->cost,
            'markup_percentage' => $pricing->tier ? $pricing->markupPercent : 'Custom',
            'profit_amount'     => $pricing->netProfit,
            // The currency final_g2g_price is actually expressed in -- EUR once
            // PricingEngine has converted it, or the supplier's own currency when no
            // published rate let it convert. Not the same thing as the product's own
            // face_value_currency (a PSN Canada card's face value is CAD; its price
            // is EUR), so the two must never be conflated when building the payload.
            'currency'          => $pricing->listCurrency,
        ];
    }

    private function extractDeliveryMethods($apiResponse): array
    {
        $ids = [];
        if (! empty($apiResponse['payload']['delivery_method_list'])) {
            foreach ($apiResponse['payload']['delivery_method_list'] as $delivery) {
                if (isset($delivery['delivery_method_id'])) {
                    $ids[] = (string) $delivery['delivery_method_id'];
                }
            }
        }
        return $ids;
    }

    /**
     * Record a successful push where the Offers module actually looks.
     *
     * upsertOffer() succeeding on G2G used to be the end of the story as far as our
     * own database was concerned -- nothing wrote the offer into marketplace_offers,
     * so the Offers screen stayed blank (or stock-stale) until someone ran Import
     * Offers by hand. Written against the same table, model and (marketplace,
     * offer_id) identity that ProcessG2GOffersSync already upserts against, so a
     * later import reconciles this row instead of duplicating it.
     *
     * The quantity and price stored here are the values this job itself just sent,
     * never re-read from the API response -- so an incomplete response can't zero
     * out real stock the way parsing it back would risk.
     */
    private function persistLocalOffer(
        Product $product,
        string $g2gProductId,
        string $offerId,
        float $price,
        string $currency,
        int $apiQty,
        ?string $serviceId,
        ?string $brandId
    ): void {
        if ($serviceId === null || $brandId === null) {
            $catalogueEntry = G2GProduct::where('product_id', $g2gProductId)->first();
            $serviceId ??= $catalogueEntry->service_id ?? null;
            $brandId   ??= $catalogueEntry->brand_id ?? null;
        }

        G2GOffer::updateOrCreate(
            ['marketplace' => self::MARKETPLACE, 'offer_id' => $offerId],
            [
                'seller_id'     => (string) config('services.g2g.user_id'),
                'offer_type'    => 'public',
                'product_id'    => $g2gProductId,
                // Neither column is nullable; ProcessG2GOffersSync falls back to the
                // same empty string when G2G's own response omits them.
                'service_id'    => $serviceId ?? '',
                'brand_id'      => $brandId ?? '',
                'offer_title'   => $product->name,
                'status'        => 'live',
                'currency'      => $currency,
                'unit_price'    => $price,
                'available_qty' => $apiQty,
                'api_qty'       => $apiQty,
            ]
        );
    }

    /**
     * How well a marketplace option fits the product.
     *
     * Two bugs lived in the old version of this, and both produced exactly the kind
     * of mismatch the client has been reporting:
     *
     *   "EUR" matched "Europe", because the currency was compared with a plain
     *   substring search. Every EUR product therefore matched the Europe option in a
     *   region group and listed against it whatever region it was really for.
     *
     *   "EUR 50" beat "EUR 25" for a 25 EUR product, because the loop kept
     *   overwriting its choice and every option matched on the currency, so the last
     *   one in the list won. The heuristic was effectively arbitrary.
     *
     * Both are fixed by matching on word boundaries and scoring rather than taking
     * the last thing that matched. The number is worth more than the currency,
     * because the currency alone cannot separate options within one group.
     */
    private function scoreAttributeName(string $attributeName, ?string $numericValue, string $currencyValue): int
    {
        $score = 0;

        if ($numericValue !== null && preg_match('/\b'.preg_quote($numericValue, '/').'\b/', $attributeName)) {
            $score += 2;
        }

        if ($currencyValue !== '' && preg_match('/\b'.preg_quote($currencyValue, '/').'\b/i', $attributeName)) {
            $score += 1;
        }

        return $score;
    }

    /**
     * Put a product in the review queue because a listing attribute needs deciding.
     *
     * Recorded with no candidate and a zero score, because this is not a failure of
     * matching — the product matched fine, the marketplace simply wants an option
     * nobody can infer. The reason text is what an operator acts on, so it carries
     * the group and the choices rather than a generic message.
     */
    private function queueAttributeReview(Product $product, AttributeUnresolvedException $e): void
    {
        MarketplaceMatchReview::updateOrCreate(
            ['marketplace' => self::MARKETPLACE, 'product_id' => $product->id],
            [
                'product_name'    => $product->name,
                'parsed_brand'    => $product->brand_slug,
                'best_score'      => 0,
                'candidate_count' => count($e->available),
                'reason'          => $e->getMessage(),
                'status'          => MarketplaceMatchReview::STATUS_PENDING,
            ]
        );
    }

    /**
     * Record a product whose G2G category could not be resolved with confidence, so
     * it can be reviewed and mapped by hand rather than listed under a guess.
     */
    private function queueCategoryReview(Product $product, CategoryUnresolvedException $e): void
    {
        MarketplaceMatchReview::updateOrCreate(
            ['marketplace' => self::MARKETPLACE, 'product_id' => $product->id],
            [
                'product_name'        => $product->name,
                'parsed_brand'        => $product->brand_slug,
                'best_score'          => $e->bestScore,
                'best_candidate_name' => $e->bestCandidateName,
                'candidate_count'     => 0,
                'reason'              => $e->getMessage(),
                'status'              => MarketplaceMatchReview::STATUS_PENDING,
            ]
        );
    }

    /**
     * Score every known G2G category against this product's own signals -- its
     * storefront classification and its raw supplier category -- instead of a single
     * blind substring lookup against one field.
     *
     * Dynamic on purpose: there is no static local-category-to-G2G-category map to
     * fall out of date as either side's taxonomy changes. A new supplier category or
     * a new G2G category is reachable the moment it shares real words with the
     * other, not after a code change teaches this method its name.
     *
     * @return array{category: ?G2GCategory, score: float, confident: bool}
     */
    private function resolveG2GCategory(Product $product): array
    {
        $tokens = $this->categorySignalTokens($product);

        if ($tokens === []) {
            return ['category' => null, 'score' => 0.0, 'confident' => false];
        }

        $categories = G2GCategory::all();

        $best      = null;
        $bestScore = 0.0;

        foreach ($categories as $category) {
            $score = $this->tokenOverlapScore($tokens, $this->tokenize($category->category_name));

            // On a tie prefer the more specific (child) category over its own
            // parent -- "Gift Cards > Amazon" over "Gift Cards" when both score the
            // same against a product that names its brand.
            if ($score > $bestScore || ($score > 0.0 && $score === $bestScore && $best !== null && $category->parent_id !== null && $best->parent_id === null)) {
                $bestScore = $score;
                $best      = $category;
            }
        }

        return [
            'category'  => $best,
            'score'     => $bestScore,
            'confident' => $best !== null && $bestScore >= self::CATEGORY_CONFIDENT,
        ];
    }

    /**
     * The words this product offers as evidence of its own category: the storefront
     * classification (store_category, already curated for exactly this gift-card
     * vs. top-up distinction — see G2GProductMatcher's use of the same column) and
     * the supplier's own free-text category, as a secondary signal.
     */
    private function categorySignalTokens(Product $product): array
    {
        $parts = [];

        $storeCategoryLabel = StoreCategory::all()[$product->store_category]['label'] ?? null;
        if ($storeCategoryLabel) {
            $parts[] = $storeCategoryLabel;
        }

        if ($product->category) {
            $parts[] = $product->category;
        }

        return $this->tokenize(implode(' ', $parts));
    }

    /** Lowercase, punctuation-stripped words, ready to compare across catalogs. */
    private function tokenize(?string $value): array
    {
        $value = strtolower((string) $value);
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';

        return array_values(array_unique(array_filter(preg_split('/\s+/', trim($value)) ?: [])));
    }

    /**
     * Jaccard overlap between two token sets, scaled to [0, 1] the same way
     * G2GProductMatcher scores a brand -- what share of the combined vocabulary the
     * two sides actually agree on, so "Gaming Gift Cards" scores high against "Gift
     * Cards" and scores nothing at all against "Game Top-Up", which shares no word
     * with it.
     */
    private function tokenOverlapScore(array $a, array $b): float
    {
        if (empty($a) || empty($b)) {
            return 0.0;
        }

        $shared = array_intersect($a, $b);

        if (empty($shared)) {
            return 0.0;
        }

        return count($shared) / count(array_unique(array_merge($a, $b)));
    }

    /**
     * Find the attribute an operator pinned for this group, if they pinned one.
     *
     * Groups are named freely by the marketplace, so they are matched loosely: a
     * group called "Denomination" or "Face Value" both answer to the locked value,
     * and "Region" and "Server Region" both answer to the locked region.
     *
     * Throws when a lock is set and the marketplace offers nothing matching it.
     * Falling back would publish against something the operator explicitly rejected,
     * and they would have no way of knowing.
     */
    private function lockedAttributeFor(array $group, ?MarketplaceProductOverride $override): ?array
    {
        if (! $override || ! $override->hasLockedAttributes()) {
            return null;
        }

        $groupName = strtolower($group['attribute_group_name'] ?? '');
        $locks     = $override->lockedAttributes();

        $wanted = match (true) {
            str_contains($groupName, 'region')                                     => $locks['region'] ?? null,
            str_contains($groupName, 'platform')                                   => $locks['platform'] ?? null,
            str_contains($groupName, 'categor')                                    => $locks['category'] ?? null,
            str_contains($groupName, 'denomination'),
            str_contains($groupName, 'value'),
            str_contains($groupName, 'amount')                                     => $locks['value'] ?? null,

            // Some marketplaces name the group after the brand itself rather than
            // after what it selects -- G2G's "1-800-FLOWERS (US)" group is really a
            // denomination picker, it just isn't spelled that way. If the group name
            // is the locked platform, the locked value is what it's there to answer.
            isset($locks['platform']) && $locks['platform'] !== ''
                && str_contains($groupName, strtolower((string) $locks['platform']))  => $locks['value'] ?? null,

            default                                                                => null,
        };

        if ($wanted === null || $wanted === '') {
            return null;
        }

        $wantedText = strtolower(trim((string) $wanted));

        foreach ($group['attribute_list'] as $attr) {
            if (! is_array($attr) || ! isset($attr['attribute_id'])) {
                continue;
            }

            $name = strtolower((string) ($attr['attribute_name'] ?? ''));

            // Compared loosely on purpose: a locked value of 25 should match
            // "EUR 25", and a locked region of EU should match "Europe (EU)".
            if ($name === $wantedText
                || str_contains($name, $wantedText)
                || (is_numeric($wanted) && str_contains($name, rtrim(rtrim(number_format((float) $wanted, 2, '.', ''), '0'), '.')))) {
                return $attr;
            }
        }

        throw new AttributeUnresolvedException(
            $group['attribute_group_name'] ?? 'attribute',
            (string) $wanted,
            array_values(array_filter(array_map(
                fn ($a) => is_array($a) ? ($a['attribute_name'] ?? null) : null,
                $group['attribute_list']
            )))
        );
    }

    private function buildAndStoreOfferAttributes(
        $apiResponse,
        string $g2gProductId,
        Product $product,
        ?MarketplaceProductOverride $override = null
    ): array {
        $offerAttributes = [];
        
        // The last number, not the first. A brand name that is itself a number
        // sequence -- "1-800-Flowers" -- puts a "1" before the real denomination,
        // and \b\d+\b matched that first: "1-800-Flowers 75 USD" resolved against
        // the "1" every attribute in the group shares, not the 75 that actually
        // distinguishes them. Denominations are conventionally stated after the
        // brand, so the last number is the safer read.
        preg_match_all('/\b\d+\b/', $product->name, $allMatches);
        $numericValue = $allMatches[0] ? end($allMatches[0]) : null;

        preg_match('/\b(USD|EUR|GBP|SEK|AED|MXN|JPY|TRY|AUD|CAD|CHF|PLN|BRL|RUB|INR|SAR)\b/i', $product->name, $currMatch);
        $currencyValue = strtoupper($currMatch[0] ?? '');

        if (! empty($apiResponse['payload']['attribute_group_list'])) {
            foreach ($apiResponse['payload']['attribute_group_list'] as $group) {
                if (empty($group['attribute_group_id'])) continue;

                $groupId = (string) $group['attribute_group_id'];

                G2GProductAttributeGroup::updateOrCreate(
                    [
                        'attribute_group_id' => $groupId,
                        'product_id'         => $g2gProductId,
                    ],
                    [
                        'attribute_group_name' => $group['attribute_group_name'] ?? 'Unknown Group',
                        'input_field'          => $group['input_field'] ?? 'select',
                        'is_required'          => isset($group['is_required']) ? (int) $group['is_required'] : 1,
                    ]
                );

                if (! empty($group['attribute_list'])) {
                    $selectedAttr = null;
                    $bestScore    = 0;
                    $tied         = false;

                    foreach ($group['attribute_list'] as $attr) {
                        if (! is_array($attr) || ! isset($attr['attribute_id'])) continue;

                        G2GProductAttribute::updateOrCreate(
                            ['attribute_id' => $attr['attribute_id']],
                            ['attribute_name' => $attr['attribute_name'] ?? 'Unknown Attribute']
                        );

                        G2GProductAttributeRelation::updateOrCreate(
                            [
                                'product_id'         => $g2gProductId,
                                'attribute_group_id' => $groupId,
                                'attribute_id'       => $attr['attribute_id'],
                            ],
                            [
                                'parent_attribute_id' => $attr['parent_attribute_id'] ?? null,
                            ]
                        );

                        $attrName = $attr['attribute_name'] ?? '';
                        $score    = $this->scoreAttributeName($attrName, $numericValue, $currencyValue);

                        if ($score > $bestScore) {
                            $bestScore    = $score;
                            $selectedAttr = $attr;
                            $tied         = false;
                        } elseif ($score === $bestScore && $score > 0) {
                            // Two options fit equally well, so neither is the answer.
                            $tied = true;
                        }
                    }

                    // A tie is not a decision. Publishing either would be a coin toss
                    // dressed up as a match.
                    if ($tied) {
                        $selectedAttr = null;
                    }

                    /*
                     * A locked attribute beats the guess above.
                     *
                     * Someone pinned it precisely because the automatic answer was
                     * wrong, so anything resolved here has to give way — otherwise
                     * their decision is silently undone on the next sync and the
                     * listing goes back to being wrong with no indication why.
                     */
                    $locked = $this->lockedAttributeFor($group, $override);

                    if ($locked !== null) {
                        $selectedAttr = $locked;
                    }

                    /*
                     * No arbitrary fallback.
                     *
                     * This used to settle for $group['attribute_list'][0] — whichever
                     * option happened to come first — so a product could publish
                     * against the wrong denomination or region and look perfectly
                     * healthy. A required attribute nobody can decide goes to the
                     * review queue instead; an optional one is simply left out.
                     */
                    if (! $selectedAttr) {
                        $isRequired = ! isset($group['is_required']) || (bool) $group['is_required'];

                        if ($isRequired) {
                            throw new AttributeUnresolvedException(
                                $group['attribute_group_name'] ?? 'attribute',
                                null,
                                array_values(array_filter(array_map(
                                    fn ($a) => is_array($a) ? ($a['attribute_name'] ?? null) : null,
                                    $group['attribute_list']
                                )))
                            );
                        }

                        continue;
                    }

                    if ($selectedAttr) {
                        $offerAttributes[] = [
                            'attribute_group_id' => $groupId,
                            'attribute_id'       => (string) $selectedAttr['attribute_id'],
                        ];
                    }
                }
            }
        }

        if (! empty($offerAttributes)) {
            $firstAttr = $offerAttributes[0];
            G2GProductMapping::where('product_id', $product->id)->update([
                'attribute_group_id' => $firstAttr['attribute_group_id'],
                'attribute_id'       => $firstAttr['attribute_id'],
            ]);
        }

        return $offerAttributes;
    }
}