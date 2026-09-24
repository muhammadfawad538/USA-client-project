<?php

namespace App\Services\Fulfilment;

/**
 * What happened when an order's codes were submitted to G2G.
 *
 *   submitted   the codes reached G2G and the order is recorded as delivered
 *   not_ready   nothing was submitted because the order is not purchased yet, or has
 *               no recorded codes yet -- safe to try again on the next webhook
 *   duplicate   already submitted, or another request is submitting right now
 *   failed      G2G rejected the submission; the claim was released, so a retry
 *               is safe
 */
final class DeliverySubmissionOutcome
{
    public const SUBMITTED = 'submitted';
    public const NOT_READY = 'not_ready';
    public const DUPLICATE = 'duplicate';
    public const FAILED    = 'failed';

    private function __construct(
        public readonly string $state,
        public readonly string $message,
    ) {}

    public static function submitted(string $message): self
    {
        return new self(self::SUBMITTED, $message);
    }

    public static function notReady(string $message): self
    {
        return new self(self::NOT_READY, $message);
    }

    public static function duplicate(string $message): self
    {
        return new self(self::DUPLICATE, $message);
    }

    public static function failed(string $message): self
    {
        return new self(self::FAILED, $message);
    }

    public function successful(): bool
    {
        return in_array($this->state, [self::SUBMITTED, self::DUPLICATE], true);
    }
}
