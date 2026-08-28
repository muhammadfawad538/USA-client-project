<?php

namespace App\Services\Suppliers\Exceptions;

/**
 * Thrown when a request would exceed a supplier's rate limit.
 *
 * The plan requires holding back before hitting a limit rather than discovering it
 * through a 429, so this is raised by our own throttle, not by the supplier.
 */
class SupplierRateLimitException extends SupplierException
{
    public function __construct(
        string $supplierKey,
        public readonly int $retryAfterSeconds,
    ) {
        parent::__construct(
            sprintf(
                'Rate limit for supplier "%s" reached. Retry in %d second(s).',
                $supplierKey,
                $retryAfterSeconds
            ),
            $supplierKey,
            ['retry_after' => $retryAfterSeconds]
        );
    }
}
