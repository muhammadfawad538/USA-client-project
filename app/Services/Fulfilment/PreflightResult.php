<?php

namespace App\Services\Fulfilment;

use App\Models\Product;

/**
 * The outcome of checking an order before any money moves.
 *
 * Three states rather than a boolean, for the same reason order results have three:
 * "do not buy this" and "buy this, cost unknown" are different instructions, and
 * collapsing them loses the one piece of information the balance check needs.
 */
final class PreflightResult
{
    private function __construct(
        public readonly bool $approved,
        public readonly ?Product $product = null,
        public readonly ?string $reason = null,
        public readonly ?float $expectedCost = null,
        public readonly ?string $costCurrency = null,
    ) {}

    public static function approve(Product $product, ?float $expectedCost, ?string $costCurrency): self
    {
        return new self(true, $product, null, $expectedCost, $costCurrency);
    }

    /** Refuse to purchase, with a reason an operator can act on. */
    public static function hold(string $reason, ?Product $product = null): self
    {
        return new self(false, $product, $reason);
    }
}
