<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Per-minute request budget for one external API.
 *
 * One implementation, shared by the supplier connectors and the G2G client, so the
 * two cannot drift apart. It counts rather than sleeps: holding a worker open to
 * wait would tie up the queue, so a caller that runs out is told how long to wait
 * and decides for itself whether to fail or come back.
 *
 * The budget is split. Background work — catalogue walks, listing pushes — stops
 * short of the limit, and the remainder is kept for calls a customer is waiting on.
 * Without that split a large sync consumes the whole minute and the next paid order
 * is refused by our own throttle before it ever reaches the API. Syncs resume where
 * they left off; a customer waiting on a code cannot.
 */
class ApiThrottle
{
    public function __construct(
        private readonly string $key,
        private readonly int $requestsPerMinute,
    ) {
    }

    /**
     * Requests per minute held back for calls a customer is waiting on.
     *
     * A quarter of the budget, and at least five, so an API with a small limit
     * still keeps room to buy.
     */
    public function reserve(): int
    {
        return max(5, intdiv($this->requestsPerMinute, 4));
    }

    /** How many requests background work may use. */
    public function backgroundCeiling(): int
    {
        return max(1, $this->requestsPerMinute - $this->reserve());
    }

    public function limit(): int
    {
        return $this->requestsPerMinute;
    }

    /**
     * Take a slot in this minute's budget.
     *
     * Returns null when the call may proceed, or the number of seconds to wait when
     * it may not. Deliberately not an exception: the supplier connectors and the
     * G2G client report a refusal differently, and each should keep saying it in
     * its own terms.
     */
    public function take(bool $priority = false): ?int
    {
        $cacheKey = $this->cacheKey();
        $used     = (int) Cache::get($cacheKey, 0);
        $ceiling  = $priority ? $this->requestsPerMinute : $this->backgroundCeiling();

        if ($used >= $ceiling) {
            return max(1, 60 - (int) now()->format('s'));
        }

        // Expires on its own, so the counter resets with the minute window.
        Cache::put($cacheKey, $used + 1, now()->addSeconds(70));

        return null;
    }

    /** How many requests have been used this minute. */
    public function used(): int
    {
        return (int) Cache::get($this->cacheKey(), 0);
    }

    private function cacheKey(): string
    {
        return 'api-throttle:'.$this->key.':'.now()->format('YmdHi');
    }
}
