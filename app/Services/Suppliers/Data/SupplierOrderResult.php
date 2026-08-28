<?php

namespace App\Services\Suppliers\Data;

/**
 * The outcome of a purchase attempt.
 *
 * Three states, not two. "Failed" and "we do not know" have to be distinguishable,
 * because a request that timed out on the way back may already have spent money —
 * retrying that is exactly how the original double-spend happened.
 */
class SupplierOrderResult
{
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED  = 'failed';
    public const STATUS_UNKNOWN = 'unknown';

    private function __construct(
        public readonly string $status,
        public readonly ?string $reference = null,
        /**
         * What was delivered, as typed items rather than bare strings.
         *
         * @var DeliveredItem[] Never log these — use maskedDeliveries().
         */
        public readonly array $deliveries = [],
        public readonly ?float $chargedAmount = null,
        public readonly ?string $chargedCurrency = null,
        public readonly ?string $error = null,
        public readonly array $raw = [],
    ) {
    }

    /**
     * @param  array<DeliveredItem|string>  $deliveries  Plain strings are accepted and
     *                                                   typed by inference, so a supplier
     *                                                   that only ever returns strings
     *                                                   still produces typed deliveries.
     */
    public static function success(
        string $reference,
        array $deliveries = [],
        ?float $chargedAmount = null,
        ?string $chargedCurrency = null,
        array $raw = []
    ): self {
        $typed = array_map(
            fn ($delivery) => $delivery instanceof DeliveredItem
                ? $delivery
                : DeliveredItem::fromSupplier((string) $delivery),
            array_values($deliveries)
        );

        return new self(self::STATUS_SUCCESS, $reference, $typed, $chargedAmount, $chargedCurrency, null, $raw);
    }

    /** The supplier answered and declined. Nothing was bought. */
    public static function failed(string $error, array $raw = []): self
    {
        return new self(self::STATUS_FAILED, null, [], null, null, $error, $raw);
    }

    /**
     * No confirmed answer — timeout, connection drop, unparseable response.
     * The order may or may not exist at the supplier. Never retry automatically.
     */
    public static function unknown(string $error, array $raw = []): self
    {
        return new self(self::STATUS_UNKNOWN, null, [], null, null, $error, $raw);
    }

    public function successful(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }

    /** True when the result needs a human to reconcile before anything is retried. */
    public function needsReconciliation(): bool
    {
        return $this->status === self::STATUS_UNKNOWN;
    }

    /**
     * The raw delivered values.
     *
     * Only for handing to the buyer or writing to `order_deliveries`. Anything that
     * ends up in a log line wants maskedDeliveries() instead.
     *
     * @return string[]
     */
    public function deliveredValues(): array
    {
        return array_map(fn (DeliveredItem $item) => $item->value, $this->deliveries);
    }

    /**
     * Safe to log: enough to tell what arrived and in what form, without the value
     * the buyer paid for.
     *
     * @return string[]
     */
    public function maskedDeliveries(): array
    {
        return array_map(fn (DeliveredItem $item) => $item->masked(), $this->deliveries);
    }
}
