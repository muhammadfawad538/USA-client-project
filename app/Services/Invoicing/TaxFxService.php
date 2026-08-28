<?php

namespace App\Services\Invoicing;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Exchange rates for tax reporting, kept deliberately separate from pricing.
 *
 * The pricing side converts to USD and adds a fee buffer, because its job is to
 * compare supplier costs conservatively. Tax reporting needs the opposite: the
 * plain published rate from a recognised source, with no buffer and no adjustment,
 * recorded alongside the figure it produced.
 *
 * Mixing the two would put a margin-safety buffer into a tax return.
 *
 * The source is configurable so it can be pointed at RBNZ or XE, and its name is
 * stored on every invoice so any figure can be traced back to where it came from.
 */
class TaxFxService
{
    public const BASE = 'NZD';

    private const CACHE_KEY = 'tax-fx:nzd';

    /**
     * The rate for converting one unit of $currency into NZD, with provenance.
     *
     * @return array{rate: float, source: string, published_at: \Illuminate\Support\Carbon}|null
     */
    public function rateToNzd(string $currency): ?array
    {
        $currency = strtoupper(trim($currency));

        if ($currency === self::BASE) {
            return [
                'rate'         => 1.0,
                'source'       => $this->sourceName(),
                'published_at' => now(),
            ];
        }

        $rates = $this->rates();

        // Feed is quoted per 1 NZD, so a currency's rate is the inverse.
        $perNzd = $rates['rates'][$currency] ?? null;

        if ($perNzd === null || (float) $perNzd <= 0) {
            Log::warning('[TAX FX] No published rate for currency; invoice will record the original amount only.', [
                'currency' => $currency,
                'source'   => $this->sourceName(),
            ]);

            return null;
        }

        return [
            'rate'         => round(1 / (float) $perNzd, 8),
            'source'       => $rates['source'],
            'published_at' => $rates['published_at'],
        ];
    }

    /**
     * Convert an amount into NZD.
     *
     * Returns null rather than a guess when no published rate exists — an invented
     * figure in a tax report is worse than an acknowledged gap.
     *
     * @return array{amount_nzd: float, fx_rate: float, fx_source: string, fx_rate_at: \Illuminate\Support\Carbon}|null
     */
    public function toNzd(float $amount, ?string $currency): ?array
    {
        // An unknown currency cannot be converted. Returning null puts the invoice
        // on the same footing as one whose rate is unavailable — flagged and left
        // out of the totals — rather than converting it at some assumed rate and
        // quietly changing the reported income.
        if ($currency === null || trim($currency) === '') {
            return null;
        }

        $rate = $this->rateToNzd($currency);

        if ($rate === null) {
            return null;
        }

        return [
            'amount_nzd' => round($amount * $rate['rate'], 4),
            'fx_rate'    => $rate['rate'],
            'fx_source'  => $rate['source'],
            'fx_rate_at' => $rate['published_at'],
        ];
    }

    /**
     * Who the rate actually came from.
     *
     * This used to default to "RBNZ" while the rates were fetched from
     * open.er-api.com, so every invoice recorded a provenance that was not true. On
     * a figure destined for a tax return that is worse than recording nothing: it
     * looks authoritative and cannot be checked.
     *
     * The name is now derived from the feed being used unless one is set explicitly,
     * so it cannot drift away from reality. Set TAX_FX_SOURCE only when the feed
     * genuinely is that source.
     */
    public function sourceName(): string
    {
        $configured = trim((string) config('services.tax_fx.source_name', ''));

        if ($configured !== '') {
            return $configured;
        }

        $url = (string) config('services.tax_fx.rates_url', '');

        return $url !== ''
            ? (parse_url($url, PHP_URL_HOST) ?: 'unknown source')
            : 'unknown source';
    }

    /**
     * @return array{rates: array<string, float>, source: string, published_at: Carbon}
     */
    private function rates(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && ! empty($cached['rates'])) {
            $cached['published_at'] = Carbon::parse($cached['published_at']);

            return $cached;
        }

        $manual = array_change_key_case((array) config('services.tax_fx.rates', []), CASE_UPPER);

        if ($manual !== []) {
            return [
                'rates'        => $manual,
                'source'       => $this->sourceName().' (manual)',
                'published_at' => now(),
            ];
        }

        $url = (string) config('services.tax_fx.rates_url', '');

        if ($url === '') {
            return ['rates' => [], 'source' => $this->sourceName(), 'published_at' => now()];
        }

        try {
            $response = Http::timeout(15)->retry(2, 500)->get($url);
            $rates = $response->json('rates') ?? $response->json('conversion_rates') ?? [];

            if (! is_array($rates) || $rates === []) {
                return ['rates' => [], 'source' => $this->sourceName(), 'published_at' => now()];
            }

            // The publication date matters for an audit trail: it is the date the
            // rate applied, not the date we happened to fetch it.
            $publishedAt = $response->json('time_last_update_utc')
                ? Carbon::parse($response->json('time_last_update_utc'))
                : now();

            $payload = [
                'rates'        => array_change_key_case($rates, CASE_UPPER),
                'source'       => $this->sourceName(),
                'published_at' => $publishedAt->toIso8601String(),
            ];

            Cache::put(self::CACHE_KEY, $payload, now()->addHours((int) config('services.tax_fx.cache_hours', 12)));

            $payload['published_at'] = $publishedAt;

            return $payload;
        } catch (Throwable $e) {
            Log::warning('[TAX FX] Could not fetch published rates.', ['error' => $e->getMessage()]);

            return ['rates' => [], 'source' => $this->sourceName(), 'published_at' => now()];
        }
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
