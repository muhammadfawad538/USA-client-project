<?php

namespace App\Services\Fulfilment;

use App\Models\Product;

/**
 * What happened when an order was put through fulfilment.
 *
 * Four states rather than success and failure, because the difference between them
 * decides what an operator is allowed to do next:
 *
 *   purchased  bought and delivered
 *   held       nothing was bought, and it is safe to retry once the cause is fixed
 *   unknown    a supplier went quiet and may already have charged us; never retry
 *              automatically
 *   duplicate  something else already claimed this order, so this run did nothing
 *
 * Collapsing held and unknown is the expensive mistake: one is a retry, the other is
 * a potential double payment.
 */
final class FulfilmentOutcome
{
    public const PURCHASED = 'purchased';
    public const HELD      = 'held';
    public const UNKNOWN   = 'unknown';
    public const DUPLICATE = 'duplicate';

    private function __construct(
        public readonly string $state,
        public readonly ?string $supplierKey = null,
        public readonly ?string $reference = null,
        public readonly ?string $message = null,
        public readonly ?Product $product = null,
        /** @var array<int, array{supplier: string, status: string, error: ?string}> */
        public readonly array $attempts = [],
        public readonly ?string $holdCode = null,
    ) {}

    public static function purchased(string $supplierKey, ?string $reference, ?Product $product, array $attempts): self
    {
        return new self(
            self::PURCHASED,
            $supplierKey,
            $reference,
            sprintf('Order fulfilled by %s.', ucfirst($supplierKey)),
            $product,
            $attempts
        );
    }

    public static function held(string $message, ?Product $product = null, array $attempts = [], ?string $holdCode = null): self
    {
        return new self(self::HELD, null, null, $message, $product, $attempts, $holdCode);
    }

    public static function unknown(?string $supplierKey, string $message, ?Product $product = null, array $attempts = [], ?string $holdCode = null): self
    {
        return new self(self::UNKNOWN, $supplierKey, null, $message, $product, $attempts, $holdCode);
    }

    public static function duplicate(string $message, ?Product $product = null): self
    {
        return new self(self::DUPLICATE, null, null, $message, $product);
    }

    public function purchasedSuccessfully(): bool
    {
        return $this->state === self::PURCHASED;
    }

    /** Whether nothing was bought, so retrying is safe once the cause is fixed. */
    public function retryable(): bool
    {
        return $this->state === self::HELD;
    }
}
