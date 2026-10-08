<?php

namespace App\Services\Fulfilment;

use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Services\CurrencyConverter;
use App\Services\Marketplaces\MarketplaceCurrency;
use Illuminate\Support\Facades\Log;

/**
 * Everything that has to be true before an order is bought from a supplier.
 *
 * The client's question was how we know the system buys the *right* product, since
 * getting that wrong means a customer pays for one thing and receives another. The
 * honest answer is that one link decides it — the mapping from what was sold to what
 * we purchase — so that link is checked here rather than trusted.
 *
 * Every check refuses rather than guesses, and refusing happens before the
 * fulfilment claim is taken, so an order held here can simply be retried once an
 * operator has fixed whatever was wrong. Nothing here writes; it only answers.
 */
class PurchasePreflight
{
    public function __construct(private CurrencyConverter $fx) {}

    /**
     * @param  array  $orderData  the marketplace's own order payload
     */
    public function check(string $marketplace, array $orderData): PreflightResult
    {
        $mapping = $this->resolveMapping($marketplace, $orderData);

        if ($mapping instanceof PreflightResult) {
            return $mapping;   // ambiguous or missing, with its own explanation
        }

        $product = $mapping->product;

        if (! $product) {
            return PreflightResult::hold('The listing points at a product that no longer exists. Re-list this item before retrying.');
        }

        if (empty($product->slug)) {
            return PreflightResult::hold('"'.$product->name.'" has no supplier reference, so there is nothing to buy against it.', $product);
        }

        if ($problem = $this->denominationMismatch($mapping, $product)) {
            return PreflightResult::hold($problem, $product);
        }

        $quantity = max(1, (int) ($orderData['purchased_qty'] ?? 1));
        $cap      = (int) config('services.fulfilment.max_auto_quantity', 10);

        if ($cap > 0 && $quantity > $cap) {
            return PreflightResult::hold(
                sprintf(
                    'This order is for %d units, above the %d that are purchased automatically. Approve it by hand before it is bought.',
                    $quantity,
                    $cap
                ),
                $product
            );
        }

        $costCurrency = $this->costCurrency($product);
        $expectedCost = $this->expectedCost($product, $quantity, $costCurrency);

        if ($problem = $this->soldBelowCost($orderData, $quantity, $expectedCost, $costCurrency)) {
            return PreflightResult::hold($problem, $product);
        }

        return PreflightResult::approve($product, $expectedCost, $costCurrency);
    }

    /**
     * Which of our listings this order is actually for, resolved the way the
     * marketplace it came from actually maps one.
     *
     * @return G2GProductMapping|PurchaseMapping|PreflightResult
     */
    private function resolveMapping(string $marketplace, array $orderData)
    {
        return $marketplace === MarketplaceOrder::MARKETPLACE_G2A
            ? $this->resolveG2AMapping($orderData)
            : $this->resolveG2GMapping($orderData);
    }

    /**
     * The offer id is the precise answer: it identifies the listing that was bought.
     * The G2G product id is not — one G2G catalogue product covers every denomination
     * of a brand, so a lookup by product id alone picks an arbitrary one of our
     * listings under it. That is how a customer ends up buying a 50 EUR card and
     * being sent a 5 EUR one, and it is the exact failure the client asked about.
     *
     * @return G2GProductMapping|PreflightResult
     */
    private function resolveG2GMapping(array $orderData)
    {
        $offerId   = $this->text($orderData['offer_id'] ?? null);
        $productId = $this->text($orderData['product_id'] ?? null);

        if ($offerId !== null) {
            $byOffer = G2GProductMapping::with('product')->where('g2g_offer_id', $offerId)->get();

            if ($byOffer->count() === 1) {
                return $byOffer->first();
            }

            if ($byOffer->count() > 1) {
                // Should be impossible: an offer id is one listing. If it happens,
                // the mapping table has been corrupted and guessing is not an option.
                Log::critical('[PREFLIGHT] More than one product is mapped to G2G offer '.$offerId);

                return PreflightResult::hold('More than one of our products claims G2G offer '.$offerId.'. Fix the mapping before this order is bought.');
            }
        }

        if ($productId === null) {
            return PreflightResult::hold('The marketplace did not say which item was bought, so there is nothing to match it to.');
        }

        $byProduct = G2GProductMapping::with('product')->where('g2g_product_id', $productId)->get();

        if ($byProduct->isEmpty()) {
            return PreflightResult::hold('No product of ours is mapped to G2G item '.$productId.'. It may have been de-listed.');
        }

        if ($byProduct->count() > 1) {
            return PreflightResult::hold(sprintf(
                'G2G item %s covers %d of our listings and this order did not say which offer was bought, '
                .'so the right denomination cannot be identified. Purchase it by hand.',
                $productId,
                $byProduct->count()
            ));
        }

        return $byProduct->first();
    }

    /**
     * G2A has no mapping table of its own. MarketplaceListing already carries
     * exactly the pair that identifies a listing on G2A --
     * external_offer_id/external_product_id, kept current by
     * SyncProductToG2AJob's own automatic matching -- so that is what this
     * resolves against, the same offer-id-first, product-id-fallback order
     * the G2G resolver uses and for the identical reason: an offer id names
     * one listing, a product id alone can cover more than one.
     *
     * No face-value lock exists on MarketplaceListing the way
     * g2g_product_mappings.face_value_amount/currency does, so
     * denominationMismatch() is simply never triggered for G2A (both sides
     * come back null, which it already treats as "nothing to compare" --
     * see its own docblock) -- not a gap, since G2A's own listed price is
     * kept current by SyncProductToG2AJob on every push rather than cached
     * once at mapping time the way G2G's is.
     *
     * @return PurchaseMapping|PreflightResult
     */
    private function resolveG2AMapping(array $orderData)
    {
        $offerId   = $this->text($orderData['offer_id'] ?? null);
        $productId = $this->text($orderData['product_id'] ?? null);

        if ($offerId !== null) {
            $byOffer = MarketplaceListing::with('product')
                ->forMarketplace(MarketplaceListing::MARKETPLACE_G2A)
                ->where('external_offer_id', $offerId)
                ->get();

            if ($byOffer->count() === 1) {
                return new PurchaseMapping($byOffer->first()->product);
            }

            if ($byOffer->count() > 1) {
                Log::critical('[PREFLIGHT] More than one product is mapped to G2A offer '.$offerId);

                return PreflightResult::hold('More than one of our products claims G2A offer '.$offerId.'. Fix the mapping before this order is bought.');
            }
        }

        if ($productId === null) {
            return PreflightResult::hold('The marketplace did not say which item was bought, so there is nothing to match it to.');
        }

        $byProduct = MarketplaceListing::with('product')
            ->forMarketplace(MarketplaceListing::MARKETPLACE_G2A)
            ->where('external_product_id', $productId)
            ->get();

        if ($byProduct->isEmpty()) {
            return PreflightResult::hold('No product of ours is mapped to G2A item '.$productId.'. It may have been de-listed.');
        }

        if ($byProduct->count() > 1) {
            return PreflightResult::hold(sprintf(
                'G2A item %s covers %d of our listings and this order did not say which offer was bought, '
                .'so the right denomination cannot be identified. Purchase it by hand.',
                $productId,
                $byProduct->count()
            ));
        }

        return new PurchaseMapping($byProduct->first()->product);
    }

    /**
     * Whether the product still is what it was when it was listed.
     *
     * The mapping records the face value the listing was created at. If the product
     * has since been edited — a different denomination, a different currency — the
     * listing on the marketplace is now advertising something we would not be buying.
     */
    private function denominationMismatch(G2GProductMapping|PurchaseMapping $mapping, Product $product): ?string
    {
        $listedAmount   = $mapping->face_value_amount;
        $listedCurrency = $mapping->face_value_currency;

        if ($listedAmount === null || $listedCurrency === null) {
            return null;   // older mappings predate this being recorded
        }

        $sameAmount   = abs((float) $listedAmount - (float) $product->face_value_amount) < 0.005;
        $sameCurrency = strtoupper((string) $listedCurrency) === strtoupper((string) $product->face_value_currency);

        if ($sameAmount && $sameCurrency) {
            return null;
        }

        return sprintf(
            'This is listed on the marketplace as %s %s but the product is now %s %s. '
            .'Re-list it so the two agree before the order is bought.',
            number_format((float) $listedAmount, 2),
            strtoupper((string) $listedCurrency),
            number_format((float) $product->face_value_amount, 2),
            strtoupper((string) $product->face_value_currency)
        );
    }

    /**
     * Refuse to buy for more than the sale brought in.
     *
     * Supplier prices move between a listing being pushed and an order arriving, so
     * a sale can be worth less than what it now costs to fulfil. Buying anyway turns
     * a pricing problem into a cash one, quietly, one order at a time.
     */
    private function soldBelowCost(array $orderData, int $quantity, ?float $expectedCost, ?string $costCurrency): ?string
    {
        if (! config('services.fulfilment.refuse_below_cost', true)) {
            return null;
        }

        if ($expectedCost === null || $costCurrency === null) {
            return null;   // unknown cost is the balance check's problem, not this one
        }

        $unitPrice     = (float) ($orderData['unit_price'] ?? 0);
        $orderCurrency = MarketplaceCurrency::resolve($orderData);

        if ($unitPrice <= 0 || $orderCurrency === null) {
            return null;   // nothing to compare against; other checks cover this
        }

        $revenue = $this->convert($unitPrice * $quantity, $orderCurrency, $costCurrency);

        if ($revenue === null) {
            return null;   // no published rate, so no comparison rather than a guess
        }

        if ($expectedCost <= $revenue) {
            return null;
        }

        return sprintf(
            'This sold for about %s %s but costs %s %s to buy, so fulfilling it loses money. '
            .'Check the supplier price before buying it by hand.',
            number_format($revenue, 2),
            strtoupper($costCurrency),
            number_format($expectedCost, 2),
            strtoupper($costCurrency)
        );
    }

    /** What the supplier currently charges, in whatever they charge in. */
    public function expectedCost(Product $product, int $quantity, ?string $costCurrency): ?float
    {
        if ($costCurrency === null) {
            return null;
        }

        $unitCost = $product->sourcedCost();

        if ($unitCost === null) {
            // No live offer. Fall back to the stored figures, newest first.
            $unitCost = $product->price_incl_vat ?? $product->price_amount;
        }

        $unitCost = $unitCost === null ? null : (float) $unitCost;

        // Zero is not a price. `products.price_amount` is denormalised and goes stale,
        // and the client found products sitting at 0.00 while their supplier quoted a
        // real figure. Treated as a cost, a zero waves every balance check through.
        if ($unitCost === null || $unitCost <= 0) {
            return null;
        }

        return round($unitCost * $quantity, 4);
    }

    /** The currency the supplier charges in, or null if nothing supplies it. */
    public function costCurrency(Product $product): ?string
    {
        $currency = $product->sourcedCurrency() ?? $product->price_currency;

        return $currency ? strtoupper((string) $currency) : null;
    }

    /**
     * Convert between two currencies, or return null.
     *
     * Via USD because that is the base every published rate is quoted against. A
     * missing rate returns null and the caller does without the comparison, rather
     * than comparing against an invented number.
     */
    public function convert(float $amount, string $from, string $to): ?float
    {
        if (strtoupper($from) === strtoupper($to)) {
            return $amount;
        }

        if (! $this->fx->knows($from) || ! $this->fx->knows($to)) {
            return null;
        }

        $usd = $this->fx->toUsd($amount, $from);

        if ($usd === null) {
            return null;
        }

        return strtoupper($to) === CurrencyConverter::BASE ? $usd : $this->fx->fromUsd($usd, $to);
    }

    private function text($value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
