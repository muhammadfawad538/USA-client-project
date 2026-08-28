<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * Raised by our own throttle before an external limit is reached.
 *
 * Extends RuntimeException so the existing `catch (Exception)` blocks around the
 * G2G calls still catch it — being throttled must degrade the same way any other
 * API problem already does, not become a new kind of crash.
 */
class ApiRateLimitException extends RuntimeException
{
    public function __construct(
        public readonly string $api,
        public readonly int $retryAfterSeconds,
    ) {
        parent::__construct(sprintf(
            'Rate limit for "%s" reached. Retry in %d second(s).',
            $api,
            $retryAfterSeconds
        ));
    }
}
