<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Supplies exchange rates, expressed as units of a currency per 1 USD.
 *
 * Rates are fetched from a provider and cached; anything configured in
 * `services.currency_rates` overrides the fetched value for that currency, so a
 * rate can be pinned by hand without waiting on a deploy or a provider.
 *
 * Two deliberate behaviours:
 *
 *   1. A failed fetch never clears the cache. A brief outage must not silently
 *      turn every price into "cannot convert" mid-sync.
 *   2. Nothing is invented. A currency the provider does not return simply has no
 *      rate, and the caller is expected to decline rather than guess.
 */
class ExchangeRateProvider
{
    private const CACHE_KEY = 'fx-rates:usd-base';

    /**
     * All known rates, keyed by uppercase currency code.
     *
     * @return array<string, float>
     */
    public function rates(): array
    {
        $manual = $this->manualRates();

        if (! (bool) config('services.currency.auto_fetch', true)) {
            return $manual;
        }

        // Manual entries win, so a pinned rate is not overwritten by the feed.
        return array_merge($this->fetchedRates(), $manual);
    }

    public function rateFor(string $currency): ?float
    {
        $currency = strtoupper(trim($currency));

        if ($currency === CurrencyConverter::BASE) {
            return 1.0;
        }

        $rate = $this->rates()[$currency] ?? null;

        return $rate !== null && $rate > 0 ? (float) $rate : null;
    }

    /** Rates pinned in config, normalised to uppercase keys. */
    private function manualRates(): array
    {
        return array_change_key_case((array) config('services.currency_rates', []), CASE_UPPER);
    }

    /**
     * Fetch from the configured provider, cached.
     *
     * The cache is only written on success — see the note above about outages.
     */
    private function fetchedRates(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        $url = (string) config('services.currency.rates_url', 'https://open.er-api.com/v6/latest/USD');

        if ($url === '') {
            return [];
        }

        try {
            $response = Http::timeout(15)->retry(2, 500)->get($url);
            $rates = $response->json('rates') ?? $response->json('conversion_rates') ?? [];

            if (! is_array($rates) || $rates === []) {
                Log::warning('[FX] Rate provider returned no rates.', ['url' => $url]);

                return [];
            }

            $rates = array_change_key_case($rates, CASE_UPPER);

            Cache::put(self::CACHE_KEY, $rates, now()->addHours((int) config('services.currency.cache_hours', 12)));

            Log::info('[FX] Refreshed exchange rates.', ['currencies' => count($rates)]);

            return $rates;
        } catch (Throwable $e) {
            // Leave whatever is cached in place rather than blanking it.
            Log::warning('[FX] Could not refresh exchange rates; continuing with what is cached.', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /** Drop the cache so the next lookup refetches. */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
