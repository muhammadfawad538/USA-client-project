<?php

namespace App\Services\Marketplaces;

use Illuminate\Support\Facades\Log;

/**
 * What currency an order was paid in, according to the marketplace.
 *
 * One implementation on purpose. There were three places deciding this — the order
 * webhook, the order backfill sync, and the supplier payment — and each invented a
 * different fallback when the marketplace said nothing: 'USD', 'MYR' and 'eur'
 * respectively. So the same order could be recorded in one currency and bought in
 * another, and the invoices built from order history over-reported income.
 */
class MarketplaceCurrency
{
    /**
     * The fields a marketplace may state the paid currency in, most authoritative
     * first. What the buyer checked out in beats what the offer was listed in.
     */
    private const FIELDS = ['checkout_currency', 'offer_currency', 'currency'];

    /**
     * Returns the ISO code, or null when the marketplace did not say.
     *
     * Null means "we do not know" and callers must treat it as such — it is never
     * quietly replaced with a default, because a wrong currency propagates into the
     * supplier purchase, the profit figure and the NZD on the invoice.
     */
    public static function resolve(array $orderData): ?string
    {
        foreach (self::FIELDS as $field) {
            $value = trim((string) ($orderData[$field] ?? ''));

            // A three-letter ISO code; anything else is not a currency.
            if (strlen($value) === 3 && ctype_alpha($value)) {
                return strtoupper($value);
            }
        }

        Log::warning('[ORDER] No currency stated by the marketplace.', [
            'order_id' => $orderData['order_id'] ?? null,
            'fields'   => array_intersect_key($orderData, array_flip(self::FIELDS)),
        ]);

        return null;
    }
}
