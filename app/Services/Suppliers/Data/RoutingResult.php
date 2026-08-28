<?php

namespace App\Services\Suppliers\Data;

/**
 * The outcome of routing one order across suppliers.
 *
 * Carries every attempt, not just the last, because "we tried three suppliers and
 * all refused" is a different operational problem from "we never had an offer",
 * and the admin alert has to be able to tell them apart.
 */
class RoutingResult
{
    public const STATUS_FULFILLED     = 'fulfilled';
    public const STATUS_NO_OFFER      = 'no_offer';
    public const STATUS_EXHAUSTED     = 'exhausted';
    public const STATUS_NEEDS_MANUAL  = 'needs_manual_reconciliation';

    private function __construct(
        public readonly string $status,
        public readonly ?string $supplierKey = null,
        public readonly ?SupplierOrderResult $order = null,
        /** @var array<int, array{supplier: string, status: string, error: ?string}> */
        public readonly array $attempts = [],
        public readonly ?string $message = null,
    ) {
    }

    public static function fulfilled(string $supplierKey, SupplierOrderResult $order, array $attempts): self
    {
        return new self(self::STATUS_FULFILLED, $supplierKey, $order, $attempts);
    }

    /** Nothing was listed for this product, or everything was out of stock/paused. */
    public static function noOffer(string $message): self
    {
        return new self(self::STATUS_NO_OFFER, null, null, [], $message);
    }

    /** Every available supplier was tried and each cleanly refused. */
    public static function exhausted(array $attempts, string $message): self
    {
        return new self(self::STATUS_EXHAUSTED, null, null, $attempts, $message);
    }

    /**
     * A supplier gave no confirmed answer. Routing stops dead here — see
     * SupplierRoutingEngine::fulfil() for why falling through would be unsafe.
     */
    public static function needsManualReconciliation(
        string $supplierKey,
        SupplierOrderResult $order,
        array $attempts,
        string $message
    ): self {
        return new self(self::STATUS_NEEDS_MANUAL, $supplierKey, $order, $attempts, $message);
    }

    public function successful(): bool
    {
        return $this->status === self::STATUS_FULFILLED;
    }

    /** Whether an operator has to look at this before anything else happens. */
    public function requiresAdminAttention(): bool
    {
        return in_array($this->status, [
            self::STATUS_NO_OFFER,
            self::STATUS_EXHAUSTED,
            self::STATUS_NEEDS_MANUAL,
        ], true);
    }

    /**
     * Whether a purchase may already exist at a supplier.
     *
     * A narrower question than requiresAdminAttention(), and the one the fulfilment
     * claim turns on. Every failure needs a person eventually; only this one means
     * money may already have moved, so only this one may keep the claim. Treating
     * them alike locked orders that were never bought into "already sent to a
     * supplier", where a retry is refused as a double spend.
     */
    public function needsReconciliation(): bool
    {
        return $this->status === self::STATUS_NEEDS_MANUAL;
    }
}
