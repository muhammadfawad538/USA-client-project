<?php

namespace App\Services\Suppliers;

/**
 * Reads a face value out of a supplier's own product name text, for a
 * supplier whose API gives no structured denomination field at all
 * (Keybin, CodesWholesale).
 *
 * Without a real face value, Product::keyFor() falls back to the literal
 * string 'VAR' for the denomination slot of a product's identity -- correct
 * for a genuinely variable-value card, but it silently merges every *fixed*
 * denomination of the same brand/region/platform onto one row when a
 * supplier simply never states one structurally. Least-cost routing then
 * picks whichever merged offer is cheapest, which can be a completely
 * different amount than the one actually sold (confirmed live: Keybin's own
 * "Steam Gift Card 50 USD" merged offers costing 9.52 / 44.15 / 47.10 EUR --
 * three different real denominations under one name).
 *
 * Deliberately narrow: a number has to stand directly next to a recognised
 * currency code or symbol to count as a denomination. Nothing about which
 * brand, amount or product is expected is built in here -- a name with no
 * such pair is left alone (null), exactly as if the supplier had never sent
 * a face value at all, rather than guessed at.
 */
class NameFaceValueParser
{
    /**
     * ISO 4217 codes a supplier name might plausibly state an amount in.
     * Not tied to any one brand, region or supplier.
     */
    private const CURRENCY_CODES = [
        'USD', 'EUR', 'GBP', 'CAD', 'AUD', 'NZD', 'CHF', 'JPY', 'SEK', 'NOK',
        'DKK', 'PLN', 'CZK', 'HUF', 'TRY', 'MXN', 'BRL', 'ZAR', 'SAR', 'AED',
        'INR', 'SGD', 'HKD', 'KRW', 'CNY', 'ILS', 'RON', 'BGN', 'HRK', 'UAH',
        'THB', 'IDR', 'MYR', 'PHP', 'VND', 'ARS', 'CLP', 'COP', 'PEN', 'QAR',
        'KWD', 'BHD', 'OMR', 'EGP', 'PKR', 'BDT', 'NGN', 'KES',
    ];

    /** Symbols mapped to the code they stand for, checked when no ISO code is written out. */
    private const SYMBOLS = [
        '€' => 'EUR',
        '£' => 'GBP',
        '$' => 'USD',
    ];

    /**
     * @return array{amount: ?float, currency: ?string}
     */
    public static function parse(?string $name): array
    {
        $name = trim((string) $name);

        $none = ['amount' => null, 'currency' => null];

        if ($name === '') {
            return $none;
        }

        // A number immediately next to a spelled-out ISO code -- "Gift Card
        // 50 EUR", "Gift Card USD 50" -- the shape a supplier's own title
        // actually uses when it states an amount in text at all. Word
        // boundaries on the code so "EURO" or "USDT" are never mistaken for
        // the currency itself.
        $codes = implode('|', self::CURRENCY_CODES);

        if (preg_match('/\b(\d+(?:[.,]\d{1,2})?)\s*('.$codes.')\b/i', $name, $m)) {
            return self::result($m[1], strtoupper($m[2]));
        }

        if (preg_match('/\b('.$codes.')\s*(\d+(?:[.,]\d{1,2})?)\b/i', $name, $m)) {
            return self::result($m[2], strtoupper($m[1]));
        }

        // A currency symbol directly against a number -- "$50", "€50".
        foreach (self::SYMBOLS as $symbol => $code) {
            if (preg_match('/'.preg_quote($symbol, '/').'\s?(\d+(?:[.,]\d{1,2})?)\b/u', $name, $m)) {
                return self::result($m[1], $code);
            }
        }

        return $none;
    }

    /** @return array{amount: ?float, currency: ?string} */
    private static function result(string $amount, string $currency): array
    {
        $value = (float) str_replace(',', '.', $amount);

        // "0 USD" states no real amount -- treated the same as finding
        // nothing, not as a genuine zero-value denomination.
        if ($value <= 0) {
            return ['amount' => null, 'currency' => null];
        }

        return ['amount' => $value, 'currency' => $currency];
    }
}
