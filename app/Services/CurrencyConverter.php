<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Converts supplier prices to a single currency so offers can be compared.
 *
 * Several suppliers quote in local currency, and least-cost routing is meaningless
 * unless costs are expressed in the same unit.
 *
 * Two rules matter here:
 *
 *   1. An unknown rate returns null. It never guesses. A fabricated rate produces a
 *      confidently wrong routing decision about real money, which is worse than
 *      admitting the comparison cannot be made.
 *   2. A buffer is added on top of every converted cost. The mid-market rate is not
 *      what you actually pay once the card issuer and the payment rail have taken
 *      their cut, so a raw conversion understates the true cost and quietly eats
 *      margin. The buffer makes converted costs deliberately pessimistic.
 */
class CurrencyConverter
{
    public const BASE = 'USD';

    public function __construct(
        private readonly ?ExchangeRateProvider $provider = null,
        /** Overrides the configured rates; used by tests. */
        private readonly array $rates = [],
    ) {
    }

    /**
     * Percentage added to every cross-currency conversion.
     *
     * Covers the spread between the mid-market rate and what actually leaves the
     * account in international fees. Applied to costs, so the effect is to make a
     * foreign-priced product look slightly more expensive than the headline rate —
     * which is the safe direction to be wrong in.
     */
    public function bufferPercent(): float
    {
        return (float) config('services.currency.buffer_percent', 2.5);
    }

    private function rateFor(string $currency): ?float
    {
        $currency = strtoupper(trim($currency));

        if ($currency === self::BASE) {
            return 1.0;
        }

        if ($this->rates !== []) {
            $rates = array_change_key_case($this->rates, CASE_UPPER);
            $rate = $rates[$currency] ?? null;

            return $rate !== null && (float) $rate > 0 ? (float) $rate : null;
        }

        return ($this->provider ?? app(ExchangeRateProvider::class))->rateFor($currency);
    }

    /**
     * Convert an amount into USD, including the fee buffer.
     *
     * Returns null when no rate is known, which callers must treat as "cannot
     * compare" rather than "free" or "zero".
     */
    public function toUsd(float $amount, string $currency): ?float
    {
        $currency = strtoupper(trim($currency));
        $rate = $this->rateFor($currency);

        if ($rate === null) {
            Log::warning('[FX] No conversion rate available; offer cannot be price-compared.', [
                'currency' => $currency,
            ]);

            return null;
        }

        $converted = $amount / $rate;

        // No buffer when nothing was actually converted.
        if ($currency === self::BASE) {
            return round($converted, 4);
        }

        return round($converted * (1 + ($this->bufferPercent() / 100)), 4);
    }

    /** Convert from USD into another currency, including the buffer. */
    public function fromUsd(float $amountUsd, string $currency): ?float
    {
        $currency = strtoupper(trim($currency));
        $rate = $this->rateFor($currency);

        if ($rate === null) {
            return null;
        }

        $converted = $amountUsd * $rate;

        if ($currency === self::BASE) {
            return round($converted, 4);
        }

        return round($converted * (1 + ($this->bufferPercent() / 100)), 4);
    }

    public function knows(string $currency): bool
    {
        return $this->rateFor($currency) !== null;
    }
}
