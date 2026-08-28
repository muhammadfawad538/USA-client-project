<?php

namespace App\Services\Suppliers\Data;

/**
 * A supplier wallet balance in one currency.
 *
 * Suppliers commonly hold several currencies at once, so checkBalance() returns a
 * collection of these rather than a single figure.
 */
class SupplierBalance
{
    public function __construct(
        public readonly string $currency,
        public readonly float $amount,
        /** Whether this is a sandbox wallet. Spending it is not real money. */
        public readonly bool $sandbox = false,
    ) {
    }

    /**
     * Whether this balance would cover a given cost.
     *
     * Note this is the supplier's reported figure and can be stale by the time an
     * order lands, so it is a pre-check, not a guarantee.
     */
    public function covers(float $cost): bool
    {
        return $this->amount >= $cost;
    }

    public function toArray(): array
    {
        return [
            'currency' => $this->currency,
            'amount'   => $this->amount,
            'sandbox'  => $this->sandbox,
        ];
    }
}
