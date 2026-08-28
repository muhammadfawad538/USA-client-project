<?php

namespace App\Services\Pricing;

use App\Models\MarkupRule;

/**
 * What a product should sell for, and the reasoning behind it.
 *
 * Carries the working, not just the number, so the dashboard can explain any price
 * and an operator can see which tier produced it.
 */
class PricingResult
{
    public function __construct(
        /** What to list at. */
        public readonly float $listPrice,
        /** What the supplier charges. */
        public readonly float $cost,
        /** Face value of the product, where known. */
        public readonly ?float $faceValue,
        /** Supplier discount against face value. Negative when cost exceeds it. */
        public readonly float $discountPercent,
        public readonly float $markupPercent,
        public readonly ?MarkupRule $tier,
        /** List price minus cost, before marketplace fees. */
        public readonly float $grossProfit,
        /** The marketplace's cut. */
        public readonly float $commissionAmount,
        /** What actually arrives: list price minus cost minus commission. */
        public readonly float $netProfit,
        public readonly float $netMarginPercent,
        /** True when the margin floor raised the price above the tier's figure. */
        public readonly bool $floorApplied,
        /** True when the supplier charges more than the product is worth. */
        public readonly bool $isNegativeTier,
        /** False when this should not go on sale without a human deciding. */
        public readonly bool $shouldList,
        /** Plain-English reasons, shown in the dashboard. */
        public readonly array $notes = [],
        /**
         * The currency the list price is expressed in.
         *
         * Retail is standardised on one currency so a buyer sees consistent pricing
         * across marketplaces, while the cost below stays in whatever the supplier
         * actually charges — converting that would break the trail every invoice and
         * tax figure is built on.
         */
        public readonly ?string $listCurrency = null,
        /** What the supplier charges in, which is not necessarily the retail currency. */
        public readonly ?string $costCurrency = null,
    ) {
    }

    /** True when the retail price had to stay in the supplier's currency. */
    public function retailCurrencyApplied(): bool
    {
        return $this->listCurrency !== null
            && $this->costCurrency !== null
            && $this->listCurrency !== $this->costCurrency;
    }

    public function tierLabel(): string
    {
        return $this->tier?->label ?? 'Default';
    }

    /** Whether the sale actually makes money once fees are taken off. */
    public function isProfitable(): bool
    {
        return $this->netProfit > 0;
    }

    public function toArray(): array
    {
        return [
            'list_price'         => round($this->listPrice, 2),
            'cost'               => round($this->cost, 2),
            'face_value'         => $this->faceValue,
            'discount_percent'   => round($this->discountPercent, 2),
            'markup_percent'     => round($this->markupPercent, 2),
            'tier'               => $this->tierLabel(),
            'gross_profit'       => round($this->grossProfit, 2),
            'commission_amount'  => round($this->commissionAmount, 2),
            'net_profit'         => round($this->netProfit, 2),
            'net_margin_percent' => round($this->netMarginPercent, 2),
            'floor_applied'      => $this->floorApplied,
            'is_negative_tier'   => $this->isNegativeTier,
            'should_list'        => $this->shouldList,
            'notes'              => $this->notes,
        ];
    }
}
