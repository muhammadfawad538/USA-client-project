<?php

namespace App\Services\Suppliers;

use App\Models\SupplierBalanceRecord;
use App\Models\SupplierProductOffer;
use App\Models\SupplierReliability;
use App\Models\Product;
use App\Services\AdminAlertService;
use App\Services\Suppliers\Data\RoutingResult;
use App\Services\Suppliers\Data\SupplierOrderResult;
use App\Services\Suppliers\Exceptions\SupplierException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Least-cost routing — plan Phase 2a Step 5.
 *
 * Two jobs:
 *
 *   rankedOffers()/cheapestOffer()  which supplier to list a product from
 *   fulfil()                        which supplier to actually buy from, with
 *                                   fallback when one refuses
 *
 * The rule that shapes everything here: fall back on a refusal, never on silence.
 * A supplier that answers "no" definitely did not charge us, so moving to the next
 * cheapest is free. A supplier that never answered may already have taken the
 * money, and buying the same item elsewhere would pay twice for one sale. That is
 * the same failure the webhook double-spend was, one layer down, so routing stops
 * and asks for a human instead.
 */
class SupplierRoutingEngine
{
    public function __construct(
        private readonly SupplierRegistry $registry,
        private readonly AdminAlertService $alerts,
    ) {
    }

    /**
     * Offers for a product, cheapest first.
     *
     * Out of stock and paused offers are excluded by the routable() scope. Ties on
     * price are broken by historical reliability, as the plan requires.
     *
     * @return Collection<int, SupplierProductOffer>
     */
    public function rankedOffers(int $productId): Collection
    {
        $offers = SupplierProductOffer::routable()
            ->where('product_id', $productId)
            // Every Relograde purchase is paid from the EUR wallet (the client's
            // instruction), whatever currency the product is quoted in: Relograde
            // converts on its own side. So a USD or SEK priced Relograde offer is
            // routable -- RelogradeConnector::placeOrder always pays in EUR.
            ->orderBy('cost_price_usd')
            ->get();

        if ($offers->count() < 2) {
            return $offers;
        }

        $scores = SupplierReliability::whereIn('supplier_key', $offers->pluck('supplier_key')->unique())
            ->get()
            ->keyBy('supplier_key')
            ->map(fn (SupplierReliability $r) => $r->score());

        // Sort by price, then by reliability descending within equal prices. Prices
        // are compared as strings at fixed precision so float representation cannot
        // make two equal costs look different.
        return $offers->sortBy([
            fn (SupplierProductOffer $a, SupplierProductOffer $b) => $this->comparePrice($a, $b)
                ?: ($scores[$b->supplier_key] ?? 0.5) <=> ($scores[$a->supplier_key] ?? 0.5),
        ])->values();
    }

    private function comparePrice(SupplierProductOffer $a, SupplierProductOffer $b): int
    {
        return bccomp(
            number_format((float) $a->cost_price_usd, 4, '.', ''),
            number_format((float) $b->cost_price_usd, 4, '.', ''),
            4
        );
    }

    /** The single offer a marketplace listing should be built from. */
    public function cheapestOffer(int $productId): ?SupplierProductOffer
    {
        return $this->rankedOffers($productId)->first();
    }

    /**
     * Buy a product, walking from cheapest supplier upward until one delivers.
     *
     * @param  array  $context  passed through to the connector — carries things like
     *                          the buyer's phone number for telecom top-ups
     */
    public function fulfil(
        int $productId,
        int $quantity,
        string $idempotencyKey,
        array $context = []
    ): RoutingResult {
        $offers = $this->rankedOffers($productId);

        if ($offers->isEmpty()) {
            $message = sprintf(
                'No supplier currently has product %d in stock. The listing should be marked out of stock.',
                $productId
            );

            Log::warning('[ROUTING] '.$message);

            $product = Product::find($productId);

            $this->alerts->outOfStockEverywhere(
                $productId,
                (string) ($product?->name ?? $product?->name ?? '')
            );

            return RoutingResult::noOffer($message);
        }

        $attempts = [];

        foreach ($offers as $offer) {
            $supplierKey = $offer->supplier_key;

            if (! $this->registry->has($supplierKey)) {
                $attempts[] = $this->attempt($supplierKey, 'skipped', 'No connector registered for this supplier.');
                continue;
            }

            $connector = $this->registry->get($supplierKey);

            if (! $connector->isConfigured()) {
                $attempts[] = $this->attempt($supplierKey, 'skipped', 'Supplier has no credentials configured.');
                continue;
            }

            // A wallet that cannot cover this order is a reason to use a different
            // supplier, not a reason to fail the sale. The customer has already paid
            // on the marketplace, and the next cheapest supplier may well be funded.
            //
            // Previously this lived in the G2G webhook and applied only to Relograde,
            // where an underfunded wallet ended the order outright. The client hit
            // exactly that with 0.33 EUR against a 5.02 EUR product.
            if ($shortfall = $this->walletShortfall($supplierKey, $offer, $quantity)) {
                $attempts[] = $this->attempt($supplierKey, 'skipped', $shortfall);

                Log::warning(sprintf('[ROUTING] Skipping %s: %s', $supplierKey, $shortfall));

                continue;
            }

            Log::info(sprintf(
                '[ROUTING] Attempting %s for product %d at %s USD.',
                $supplierKey,
                $productId,
                number_format((float) $offer->cost_price_usd, 4)
            ));

            try {
                $result = $connector->placeOrder($offer->supplier_sku, $quantity, $idempotencyKey, $context);
            } catch (SupplierException $e) {
                // Throttled, or configuration went missing mid-run. Nothing was
                // sent, so the next supplier is safe to try.
                $attempts[] = $this->attempt($supplierKey, 'skipped', $e->getMessage());
                continue;
            } catch (Throwable $e) {
                // An unexpected error inside the connector. Whether a request went
                // out is unknowable from here, so this is treated as silence.
                return $this->haltForReconciliation(
                    $supplierKey,
                    SupplierOrderResult::unknown($e->getMessage()),
                    $attempts,
                    $idempotencyKey,
                    $e->getMessage()
                );
            }

            if ($result->successful()) {
                SupplierReliability::forSupplier($supplierKey)->recordSuccess();
                $attempts[] = $this->attempt($supplierKey, 'success', null);

                Log::info(sprintf('[ROUTING] %s fulfilled %s.', $supplierKey, $idempotencyKey));

                return RoutingResult::fulfilled($supplierKey, $result, $attempts);
            }

            if ($result->needsReconciliation()) {
                return $this->haltForReconciliation($supplierKey, $result, $attempts, $idempotencyKey, $result->error ?? '');
            }

            // A clean refusal. Nothing was charged, so continue down the list.
            SupplierReliability::forSupplier($supplierKey)->recordFailure();
            $attempts[] = $this->attempt($supplierKey, 'failed', $result->error);

            Log::warning(sprintf(
                '[ROUTING] %s refused %s (%s). Falling back to next cheapest.',
                $supplierKey,
                $idempotencyKey,
                $result->error ?? 'no reason given'
            ));
        }

        $message = sprintf(
            'All %d supplier(s) failed for product %d. The order must not be marked delivered; it needs admin attention.',
            count($attempts),
            $productId
        );

        Log::error('[ROUTING] '.$message, ['attempts' => $attempts]);

        $this->alerts->orderFailed(
            $idempotencyKey,
            sprintf('Tried %d supplier(s), all declined.', count($attempts)),
            ['product_id' => $productId, 'attempts' => $attempts]
        );

        return RoutingResult::exhausted($attempts, $message);
    }

    /**
     * Whether this supplier's wallet is known to be too empty for this order.
     *
     * Only a *known* shortfall skips a supplier. No reading, or a stale one, means we
     * do not know — and refusing to try on the strength of missing data would stop
     * every order the moment the hourly balance check failed. The supplier's own
     * refusal is the backstop in that case, and it costs nothing.
     */
    private function walletShortfall(string $supplierKey, SupplierProductOffer $offer, int $quantity): ?string
    {
        if ($offer->currency === null) {
            return null;   // an offer with no currency is paused long before this
        }

        // Relograde is always paid from the EUR wallet, so an offer quoted in another
        // currency cannot be compared with that wallet without a rate. Unknown, so
        // not a reason to skip; Relograde's own refusal is the backstop.
        if ($supplierKey === 'relograde' && strtoupper($offer->currency) !== 'EUR') {
            return null;
        }

        $balance = SupplierBalanceRecord::forSupplier($supplierKey)
            ->where('currency', strtoupper($offer->currency))
            ->latest('checked_at')
            ->first();

        if ($balance === null || $balance->isStale()) {
            return null;
        }

        $cost = (float) $offer->cost_price * $quantity;

        if ((float) $balance->amount >= $cost) {
            return null;
        }

        return sprintf(
            'The %s wallet holds %s %s, short of the %s this order needs.',
            strtoupper($offer->currency),
            number_format((float) $balance->amount, 2),
            strtoupper($offer->currency),
            number_format($cost, 2)
        );
    }

    /**
     * Stop routing because a supplier gave no confirmed answer.
     *
     * Deliberately does not try the next supplier. The order may exist at this
     * supplier already, and buying it again elsewhere would pay twice for one sale.
     */
    private function haltForReconciliation(
        string $supplierKey,
        SupplierOrderResult $result,
        array $attempts,
        string $idempotencyKey,
        string $error
    ): RoutingResult {
        SupplierReliability::forSupplier($supplierKey)->recordIndeterminate();
        $attempts[] = $this->attempt($supplierKey, 'unknown', $error);

        $message = sprintf(
            'No confirmed response from %s for %s. Routing stopped without trying another supplier, '
            .'because that order may already exist. Check the %s account before retrying.',
            $supplierKey,
            $idempotencyKey,
            $supplierKey
        );

        Log::critical('[ROUTING] '.$message, ['error' => $error]);

        $this->alerts->orderNeedsReconciliation($idempotencyKey, $supplierKey, $error, ['attempts' => $attempts]);

        return RoutingResult::needsManualReconciliation($supplierKey, $result, $attempts, $message);
    }

    private function attempt(string $supplier, string $status, ?string $error): array
    {
        return ['supplier' => $supplier, 'status' => $status, 'error' => $error];
    }
}
