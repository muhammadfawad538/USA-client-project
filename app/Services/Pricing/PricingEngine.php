<?php

namespace App\Services\Pricing;

use App\Models\MarketplaceProductOverride;
use App\Models\MarkupRule;
use App\Models\Product;
use App\Models\Settings;
use App\Services\CurrencyConverter;

/**
 * Works out what a product should sell for — plan Phase 2a Step 8.
 *
 * The model is the client's: the deeper the supplier discount, the higher the
 * markup. That structure already existed and is kept. What is added here is the
 * handling of the cases it did not cover.
 *
 * Extracted from SyncProductToG2GJob so pricing can be reasoned about and tested
 * on its own, rather than only as a side effect of syncing.
 */
class PricingEngine
{
    /**
     * Price a product.
     *
     * @param  array{supplier_key?: string, marketplace?: string, commission_rate?: float}  $context
     */
    public function price(Product $product, array $context = []): PricingResult
    {
        $marketplace = $context['marketplace'] ?? 'g2g';
        $notes       = [];

        /*
         * What we actually pay, taken from the offer a purchase would use.
         *
         * The stored `price_amount` is written by whichever supplier sync last
         * touched the row, so it goes stale as soon as an offer is retired. On
         * staging that left products showing a cost of zero while their suppliers
         * were quoting real prices — and because this method read the same column,
         * they were being *priced* from zero too, not merely displayed wrong.
         *
         * The live offers are the truth. The stored columns remain as a fallback
         * for products that predate the multi-supplier catalogue.
         */
        $sourced = $product->sourcedCost();

        $cost = $sourced !== null && $sourced > 0
            ? $sourced
            : (float) ($product->price_incl_vat ?? $product->price_amount ?? $product->retail_value ?? 0.0);
        $faceValue = $product->face_value_amount !== null
            ? (float) $product->face_value_amount
            : ($product->retail_value !== null ? (float) $product->retail_value : null);

        // A manual price scoped to this one marketplace wins first -- the client's
        // own ask: changing a product's price on, say, G2A must never leak into
        // G2G's own price for the same product. Checked ahead of the global
        // override below, which has no marketplace of its own at all.
        $marketplaceOverride = MarketplaceProductOverride::forMarketplace($marketplace)
            ->where('product_id', $product->id)
            ->whereNotNull('manual_price')
            ->first();

        if ($marketplaceOverride !== null) {
            return $this->manualOverride(
                $product,
                $cost,
                $faceValue,
                $marketplace,
                $context,
                overridePrice: (float) $marketplaceOverride->manual_price,
                overrideCurrency: $marketplaceOverride->manual_price_currency,
            );
        }

        // A manually set price wins outright. This is the per-product override the
        // plan asks for, and it is already how the dashboard's edit screen works.
        // Global, not marketplace-scoped -- the same caveat applies here as above,
        // which is exactly why the marketplace-specific check runs first.
        if ((int) $product->is_edited === 1 && $product->retail_value !== null) {
            return $this->manualOverride($product, $cost, $faceValue, $marketplace, $context);
        }

        $discount        = $this->productDiscount($product, $cost, $faceValue);
        $discountPercent = $discount['percent'];
        $isNegative      = $discountPercent < 0;

        if (! $discount['reliable']) {
            $notes[] = $discount['reason'];
        }

        $tier = $this->resolveTier($discountPercent, $context['supplier_key'] ?? null, $marketplace);

        if (! $tier) {
            $notes[] = 'No markup rule matched; used the default markup.';
        }

        $markupPercent = $tier ? (float) $tier->markup_percentage : 20.0;

        $listPrice = $this->round($cost * (1 + ($markupPercent / 100)));

        // Raise to the floor if the tier's price does not clear it. Never lower —
        // the floor is a minimum, not a target.
        $floorApplied = false;
        $commissionRate = $this->commissionRate($marketplace, $context);

        $flooredPrice = $this->applyMarginFloor($listPrice, $cost, $commissionRate);

        if ($flooredPrice > $listPrice) {
            $listPrice    = $flooredPrice;
            $floorApplied = true;
            $notes[]      = 'Price raised to meet the minimum margin floor.';
        }

        $figures = $this->profitFigures($listPrice, $cost, $commissionRate);

        $shouldList = true;

        if ($isNegative) {
            $notes[] = sprintf(
                'Supplier cost (%s) exceeds the product face value (%s).',
                number_format($cost, 2),
                $faceValue !== null ? number_format($faceValue, 2) : 'unknown'
            );

            if ($this->negativeTierPolicy() === 'review') {
                $shouldList = false;
                $notes[]    = 'Held for review: negative-tier products are not listed automatically.';
            }
        }

        // Negative-tier products push automatically whenever the negative-tier
        // policy allows it at all (Mohammed, per the negative-tier policy decided
        // above), even when the resulting price does not clear a profit after
        // commission. The note is kept either way so the loss is visible on the
        // product rather than silent.
        if ($figures['net_profit'] <= 0) {
            $notes[] = 'This price does not make a profit after marketplace commission.';

            if (! $isNegative) {
                $shouldList = false;
                $notes[]    = 'Held for review.';
            }
        }

        // An unreliable discount means the tier is a guess, and the tier decides the
        // markup. Publishing on that basis is how a card worth 20 ends up listed at
        // 27 in the highest-margin tier.
        if (! $discount['reliable']) {
            $shouldList = false;
        }

        /*
         * Retail is standardised on one currency, EUR by default.
         *
         * Most suppliers quote in euros and the client wants one consistent retail
         * currency across marketplaces. Only the *sell* side is converted: the cost
         * stays in whatever the supplier actually charges, because every invoice,
         * margin and NZD tax figure is built on that and rewriting it would break
         * the trail back to what was really paid.
         */
        $costCurrency = $this->costCurrencyFor($product);
        $retail       = $this->toRetailCurrency($listPrice, $costCurrency, $figures, $notes);
        $retail       = $this->applyRetailPriceFloor($retail, $notes);

        return new PricingResult(
            listPrice: $retail['list_price'],
            cost: $cost,
            faceValue: $faceValue,
            discountPercent: $discountPercent,
            markupPercent: $markupPercent,
            tier: $tier,
            grossProfit: $retail['gross_profit'],
            commissionAmount: $retail['commission'],
            netProfit: $retail['net_profit'],
            netMarginPercent: $figures['net_margin_percent'],
            floorApplied: $floorApplied,
            isNegativeTier: $isNegative,
            shouldList: $shouldList,
            notes: $notes,
            listCurrency: $retail['currency'],
            costCurrency: $costCurrency,
        );
    }

    /** The currency the supplier actually charges in. */
    private function costCurrencyFor(Product $product): ?string
    {
        $sourced = $product->sourcedCurrency();

        if ($sourced) {
            return $sourced;
        }

        return $product->price_currency ? strtoupper($product->price_currency) : null;
    }

    /**
     * Express the sell side in the configured retail currency.
     *
     * Refuses rather than guesses. If the rate is unknown the price stays in the
     * supplier's currency and says so — a converted figure at an invented rate
     * would misprice the product on a live marketplace, which is the same class of
     * mistake as inventing a currency on an order.
     *
     * @return array{list_price: float, gross_profit: float, commission: float, net_profit: float, currency: ?string}
     */
    private function toRetailCurrency(float $listPrice, ?string $costCurrency, array $figures, array &$notes): array
    {
        $native = [
            'list_price'   => $listPrice,
            'gross_profit' => $figures['gross_profit'],
            'commission'   => $figures['commission'],
            'net_profit'   => $figures['net_profit'],
            'currency'     => $costCurrency,
        ];

        $retailCurrency = strtoupper((string) config('services.pricing.retail_currency', 'EUR'));

        if ($retailCurrency === '' || $costCurrency === null || $costCurrency === $retailCurrency) {
            return $native + ['currency' => $costCurrency ?: ($retailCurrency ?: null)];
        }

        $converted = $this->convertForRetail($listPrice, $costCurrency, $retailCurrency);

        if ($converted === null) {
            $notes[] = sprintf(
                'No published rate from %s to %s, so the price stays in %1$s rather than being converted at a guess.',
                $costCurrency,
                $retailCurrency
            );

            return $native;
        }

        $rate = $converted / max(0.0001, $listPrice);

        return [
            'list_price'   => $this->round($converted),
            'gross_profit' => $this->round($figures['gross_profit'] * $rate),
            'commission'   => $this->round($figures['commission'] * $rate),
            'net_profit'   => $this->round($figures['net_profit'] * $rate),
            'currency'     => $retailCurrency,
        ];
    }

    /**
     * The absolute floor a listing may show at, whatever its margin.
     *
     * Distinct from applyMarginFloor() above, which protects profit and runs
     * before conversion, against the supplier's own currency. This one protects
     * the storefront from a listing nobody takes seriously: a cluster of very
     * cheap Reloadly top-ups (regional variants of the same $0.198 product) were
     * converging on the identical €0.21 after the standard markup and currency
     * conversion — a real price, correctly computed, that just isn't one worth
     * selling at. Configurable, and off (0) leaves every price exactly as
     * computed, but defaults to 0.50 so this actually takes effect rather than
     * merely being available and unset.
     */
    private function applyRetailPriceFloor(array $retail, array &$notes): array
    {
        $floor = (float) Settings::getByKey('pricing_minimum_retail_price', 0.50);

        if ($floor <= 0 || $retail['list_price'] <= 0 || $retail['list_price'] >= $floor) {
            return $retail;
        }

        // Profit figures are scaled with the price rather than left stale, the same
        // way toRetailCurrency() scales them for a currency conversion above.
        $scale = $floor / $retail['list_price'];

        $notes[] = sprintf(
            'Price raised from %s to the %s minimum listing price.',
            number_format($retail['list_price'], 2),
            number_format($floor, 2)
        );

        return [
            'list_price'   => $this->round($floor),
            'gross_profit' => $this->round($retail['gross_profit'] * $scale),
            'commission'   => $this->round($retail['commission'] * $scale),
            'net_profit'   => $this->round($retail['net_profit'] * $scale),
            'currency'     => $retail['currency'],
        ];
    }

    private function convertForRetail(float $amount, string $from, string $to): ?float
    {
        $converter = app(\App\Services\CurrencyConverter::class);

        $inUsd = $converter->toUsd($amount, $from);

        return $inUsd === null ? null : $converter->fromUsd($inUsd, $to);
    }

    /**
     * Supplier discount against face value, as a percentage.
     *
     * Negative when the supplier charges more than the product is worth — which is
     * the client's "negative tier". Both figures must already be in the same
     * currency; use productDiscount() to get that guarantee.
     */
    public function discountPercent(?float $faceValue, float $cost): float
    {
        if ($faceValue === null || $faceValue <= 0) {
            return 0.0;
        }

        return (($faceValue - $cost) / $faceValue) * 100;
    }

    /**
     * The discount for a product, with its currencies reconciled.
     *
     * Face value and cost are not always quoted in the same currency: a 500 CZK
     * card can carry a cost of 21.34 EUR. Comparing those two numbers directly
     * reports a 95.7% discount, which lands the product in the deepest markup tier
     * and lists a card worth about 20 EUR at nearly 28. Roughly a fifth of the
     * catalog is priced this way, so this is not an edge case.
     *
     * Where the currencies differ, both sides are converted before comparing. If no
     * rate is available the discount is reported as unreliable rather than
     * fabricated, and the caller holds the product back instead of pricing it on a
     * number that is not real.
     *
     * @return array{percent: float, reliable: bool, reason: string}
     */
    public function productDiscount(Product $product, float $cost, ?float $faceValue): array
    {
        if ($faceValue === null || $faceValue <= 0) {
            return ['percent' => 0.0, 'reliable' => true, 'reason' => ''];
        }

        $faceCurrency = strtoupper(trim((string) ($product->face_value_currency ?? '')));
        $costCurrency = strtoupper(trim((string) ($product->price_currency ?? '')));

        // Nothing to reconcile when either side is unlabelled or they already agree.
        if ($faceCurrency === '' || $costCurrency === '' || $faceCurrency === $costCurrency) {
            return [
                'percent'  => $this->discountPercent($faceValue, $cost),
                'reliable' => true,
                'reason'   => '',
            ];
        }

        $fx = app(CurrencyConverter::class);

        $faceInUsd = $fx->toUsd($faceValue, $faceCurrency);
        $costInUsd = $fx->toUsd($cost, $costCurrency);

        if ($faceInUsd === null || $costInUsd === null) {
            return [
                'percent'  => 0.0,
                'reliable' => false,
                'reason'   => sprintf(
                    'Face value is in %s but cost is in %s, and no exchange rate is configured for the pair. '
                    .'The discount cannot be calculated, so no markup tier can be applied.',
                    $faceCurrency,
                    $costCurrency
                ),
            ];
        }

        return [
            'percent'  => $this->discountPercent($faceInUsd, $costInUsd),
            'reliable' => true,
            'reason'   => '',
        ];
    }

    /**
     * Find the tier a discount falls into.
     *
     * Picks the highest rule whose minimum is at or below the discount, rather than
     * requiring the discount to sit inside a min/max pair. The stored ranges have
     * gaps — 0-10, 11-20, 21.01-100 — so a 10.5% discount matched nothing and
     * silently fell back to a hardcoded default. Reading the boundaries as "from
     * this discount upward" closes those gaps without needing the data rewritten.
     *
     * A rule naming this supplier or marketplace beats a general one, which is how
     * per-supplier markup and independent G2G/G2A pricing are supported.
     */
    public function resolveTier(float $discountPercent, ?string $supplierKey = null, ?string $marketplace = null): ?MarkupRule
    {
        $candidates = MarkupRule::query()
            ->where('is_active', true)
            ->where('min_discount', '<=', $discountPercent)
            ->where(function ($q) use ($supplierKey) {
                $q->whereNull('supplier_key');

                if ($supplierKey) {
                    $q->orWhere('supplier_key', $supplierKey);
                }
            })
            ->where(function ($q) use ($marketplace) {
                $q->whereNull('marketplace');

                if ($marketplace) {
                    $q->orWhere('marketplace', $marketplace);
                }
            })
            ->orderByDesc('min_discount')
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        // Among rules at the same discount boundary, the most specific wins.
        $best = $candidates->first();

        return $candidates
            ->filter(fn (MarkupRule $r) => (float) $r->min_discount === (float) $best->min_discount)
            ->sortByDesc(fn (MarkupRule $r) => ($r->supplier_key ? 2 : 0) + ($r->marketplace ? 1 : 0))
            ->first();
    }

    /**
     * The marketplace's cut, as a percentage.
     *
     * Defaults to zero rather than an assumed rate: a made-up commission would
     * misstate every profit figure in the dashboard. Set the real rate in settings
     * and the margins become accurate.
     */
    public function commissionRate(string $marketplace, array $context = []): float
    {
        if (isset($context['commission_rate'])) {
            return (float) $context['commission_rate'];
        }

        return (float) Settings::getByKey('pricing_commission_rate_'.strtolower($marketplace), 0);
    }

    /**
     * Smallest price that satisfies both configured floors.
     */
    private function applyMarginFloor(float $listPrice, float $cost, float $commissionRate): float
    {
        $floorAmount  = (float) Settings::getByKey('pricing_margin_floor_amount', 0);
        $floorPercent = (float) Settings::getByKey('pricing_margin_floor_percent', 0);

        if ($floorAmount <= 0 && $floorPercent <= 0) {
            return $listPrice;
        }

        $required = $listPrice;

        // net = price - cost - (price * rate)  =>  price = (net + cost) / (1 - rate)
        $rate = $commissionRate / 100;

        if ($rate >= 1) {
            return $listPrice;
        }

        if ($floorAmount > 0) {
            $required = max($required, ($floorAmount + $cost) / (1 - $rate));
        }

        if ($floorPercent > 0) {
            // net >= price * floorPercent  =>  price(1 - rate - floorPercent) >= cost
            $denominator = 1 - $rate - ($floorPercent / 100);

            if ($denominator > 0) {
                $required = max($required, $cost / $denominator);
            }
        }

        return $this->round($required);
    }

    /**
     * @return array{gross_profit: float, commission: float, net_profit: float, net_margin_percent: float}
     */
    private function profitFigures(float $listPrice, float $cost, float $commissionRate): array
    {
        $commission = $this->round($listPrice * ($commissionRate / 100));
        $gross      = $this->round($listPrice - $cost);
        $net        = $this->round($gross - $commission);

        return [
            'gross_profit'       => $gross,
            'commission'         => $commission,
            'net_profit'         => $net,
            'net_margin_percent' => $listPrice > 0 ? round(($net / $listPrice) * 100, 2) : 0.0,
        ];
    }

    private function manualOverride(
        Product $product,
        float $cost,
        ?float $faceValue,
        string $marketplace,
        array $context,
        ?float $overridePrice = null,
        ?string $overrideCurrency = null
    ): PricingResult {
        // overridePrice is the marketplace-scoped override's own figure; falling
        // back to the product's global retail_value is what the pre-existing,
        // non-marketplace-scoped override still uses.
        $listPrice      = $this->round($overridePrice ?? (float) $product->retail_value);
        $commissionRate = $this->commissionRate($marketplace, $context);
        $figures        = $this->profitFigures($listPrice, $cost, $commissionRate);

        $notes = [$overridePrice !== null
            ? sprintf('Manually set price for %s; markup rules were not applied.', strtoupper($marketplace))
            : 'Manually set price; markup rules were not applied.'];

        if ($figures['net_profit'] <= 0) {
            $notes[] = 'This manual price does not make a profit after marketplace commission.';
        }

        // Same currency-aware comparison as the automatic path, so the discount
        // shown against a manual price is not the raw cross-currency nonsense.
        $discount = $this->productDiscount($product, $cost, $faceValue);

        return new PricingResult(
            listPrice: $listPrice,
            cost: $cost,
            faceValue: $faceValue,
            discountPercent: $discount['percent'],
            markupPercent: $cost > 0 ? round((($listPrice - $cost) / $cost) * 100, 2) : 0.0,
            tier: null,
            grossProfit: $figures['gross_profit'],
            commissionAmount: $figures['commission'],
            netProfit: $figures['net_profit'],
            netMarginPercent: $figures['net_margin_percent'],
            floorApplied: false,
            isNegativeTier: $discount['reliable'] && $discount['percent'] < 0,
            // A deliberate manual price is respected even when it looks unprofitable
            // — the owner may be clearing stock. It is flagged, not overridden.
            shouldList: true,
            notes: $notes,
            listCurrency: $overrideCurrency,
        );
    }

    private function negativeTierPolicy(): string
    {
        return strtolower((string) Settings::getByKey('pricing_negative_tier_policy', 'review'));
    }

    private function round(float $value): float
    {
        return (float) number_format($value, 2, '.', '');
    }
}
