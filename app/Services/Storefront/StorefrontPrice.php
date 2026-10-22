<?php

namespace App\Services\Storefront;

use App\Models\Product;
use App\Services\CurrencyConverter;
use App\Services\Pricing\PricingEngine;

/**
 * What a product costs a shopper, in the currency they are looking at.
 *
 * Two steps, and the second is optional. The pricing engine produces the sell price
 * in the retail currency, which is the real price; this converts it for display when
 * a visitor has asked to see another currency.
 *
 * Conversion never invents a rate. Where none is published the price stays in the
 * retail currency and says so, which is the same rule the rest of the system follows
 * — a made-up rate on a storefront is a customer paying a number we made up.
 */
class StorefrontPrice
{
    public function __construct(
        private readonly PricingEngine $pricing,
        private readonly CurrencyConverter $fx,
    ) {}

    /**
     * @return array{amount: float|null, currency: string, converted: bool, note: string|null}
     */
    public function forDisplay(Product $product, string $displayCurrency): array
    {
        // Its own marketplace scope, not G2G's by default (price()'s own
        // fallback) -- so a markup rule or commission setting scoped to
        // "storefront" on the Markup Rules screen actually applies here,
        // independently of G2G/G2A pricing.
        $result   = $this->pricing->price($product, ['marketplace' => 'storefront']);
        $currency = strtoupper((string) ($result->listCurrency ?? config('services.pricing.retail_currency', 'EUR')));
        $amount   = $result->listPrice;

        if ($amount <= 0) {
            return ['amount' => null, 'currency' => $currency, 'converted' => false, 'note' => 'Price unavailable'];
        }

        $displayCurrency = strtoupper($displayCurrency);

        if ($displayCurrency === $currency) {
            return ['amount' => $amount, 'currency' => $currency, 'converted' => false, 'note' => null];
        }

        $converted = $this->convert($amount, $currency, $displayCurrency);

        if ($converted === null) {
            // No published rate. Shown in the currency it is genuinely priced in
            // rather than converted at a guess.
            return ['amount' => $amount, 'currency' => $currency, 'converted' => false, 'note' => null];
        }

        return [
            'amount'    => round($converted, 2),
            'currency'  => $displayCurrency,
            'converted' => true,
            // Said plainly, because the amount charged is the retail one.
            'note'      => 'Approximate. Charged in '.$currency.'.',
        ];
    }

    /** Formatted for a page, with the currency code rather than a guessed symbol. */
    public function format(array $price): string
    {
        if ($price['amount'] === null) {
            return $price['note'] ?? 'Unavailable';
        }

        return number_format($price['amount'], 2).' '.$price['currency'];
    }

    private function convert(float $amount, string $from, string $to): ?float
    {
        if (! $this->fx->knows($from) || ! $this->fx->knows($to)) {
            return null;
        }

        $usd = $this->fx->toUsd($amount, $from);

        if ($usd === null) {
            return null;
        }

        return $to === CurrencyConverter::BASE ? $usd : $this->fx->fromUsd($usd, $to);
    }
}
