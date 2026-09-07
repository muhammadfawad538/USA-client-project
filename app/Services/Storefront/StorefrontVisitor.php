<?php

namespace App\Services\Storefront;

use App\Services\CurrencyConverter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * Who is browsing: which region they are shopping from, and what currency to show.
 *
 * The two are deliberately separate, which is the client's own instruction: "Currency
 * is separate from toggle, always shows native currency for that customer country."
 * Someone in Germany may want to see prices in euros while browsing the global
 * catalogue; changing the display currency must not quietly start showing them
 * German-only stock, and vice versa.
 *
 * Region is chosen, not guessed. There is no IP lookup here on purpose: getting it
 * wrong means either hiding stock a customer could have bought, or showing them a key
 * that will not redeem where they live. Until a geolocation source is configured, the
 * honest default is global-only, which is what everyone can use.
 */
class StorefrontVisitor
{
    private const REGION_KEY   = 'storefront.region';
    private const CURRENCY_KEY = 'storefront.currency';
    private const LOCALE_KEY   = 'storefront.locale';

    /**
     * A coarse guess from the country subtag in a browser's Accept-Language header
     * to the currency that country trades in. Only the storefront's largest markets
     * are worth guessing at; anything unmapped — or without a live rate — falls back
     * to the retail currency rather than inventing one. This never touches region:
     * the client's rule there is chosen, not guessed, because a wrong region guess
     * can show a customer a key that will not redeem where they live. A currency
     * guess only changes how a price is displayed, so it carries none of that risk.
     */
    private const LOCALE_CURRENCIES = [
        'US' => 'USD', 'GB' => 'GBP', 'CA' => 'CAD', 'AU' => 'AUD', 'NZ' => 'NZD',
        'DE' => 'EUR', 'FR' => 'EUR', 'ES' => 'EUR', 'IT' => 'EUR', 'NL' => 'EUR',
        'IE' => 'EUR', 'PT' => 'EUR', 'BE' => 'EUR', 'AT' => 'EUR', 'FI' => 'EUR',
        'GR' => 'EUR', 'PL' => 'PLN', 'SE' => 'SEK', 'NO' => 'NOK', 'DK' => 'DKK',
        'CH' => 'CHF', 'CZ' => 'CZK', 'HU' => 'HUF', 'RO' => 'RON', 'TR' => 'TRY',
        'RU' => 'RUB', 'UA' => 'UAH', 'IN' => 'INR', 'PK' => 'PKR', 'BD' => 'BDT',
        'CN' => 'CNY', 'JP' => 'JPY', 'KR' => 'KRW', 'HK' => 'HKD', 'SG' => 'SGD',
        'MY' => 'MYR', 'TH' => 'THB', 'PH' => 'PHP', 'ID' => 'IDR', 'VN' => 'VND',
        'AE' => 'AED', 'SA' => 'SAR', 'IL' => 'ILS', 'ZA' => 'ZAR', 'NG' => 'NGN',
        'EG' => 'EGP', 'BR' => 'BRL', 'MX' => 'MXN', 'AR' => 'ARS', 'CL' => 'CLP',
        'CO' => 'COP',
    ];

    public function __construct(
        private readonly CurrencyConverter $fx,
        private readonly Request $request,
    ) {}

    /** The region this visitor is shopping from, or null for the global catalogue. */
    public function region(): ?string
    {
        $region = Session::get(self::REGION_KEY);

        return is_string($region) && $region !== '' ? strtoupper($region) : null;
    }

    public function setRegion(?string $region): void
    {
        $region = $region ? strtoupper(trim($region)) : null;

        $region === null || $region === 'GLOBAL'
            ? Session::forget(self::REGION_KEY)
            : Session::put(self::REGION_KEY, $region);
    }

    /**
     * The currency prices are shown in.
     *
     * Defaults to the retail currency the catalogue is priced in, so nothing is
     * converted until a visitor asks for it.
     */
    public function currency(): string
    {
        $currency = Session::get(self::CURRENCY_KEY);

        if (is_string($currency) && $currency !== '') {
            return strtoupper($currency);
        }

        return $this->detectCurrency() ?? $this->retailCurrency();
    }

    /**
     * A first-visit default for a shopper who has never chosen a currency here.
     *
     * A signed-in customer's own stored preference (set from whatever they were
     * seeing when they registered — see AccountController) wins over a locale
     * guess. Either is only used when we hold a real rate for it; an unknown or
     * unmapped currency falls through to the retail default rather than guessing.
     */
    private function detectCurrency(): ?string
    {
        $customer = Auth::guard('customer')->user();

        if ($customer && $customer->currency && $this->fx->knows($customer->currency)) {
            return strtoupper($customer->currency);
        }

        $guessed = $this->currencyFromAcceptLanguage();

        return $guessed && $this->fx->knows($guessed) ? $guessed : null;
    }

    private function currencyFromAcceptLanguage(): ?string
    {
        $header = (string) $this->request->header('Accept-Language', '');

        // The browser's top preference; "en-GB" carries a country subtag, "en"
        // alone does not and is left unmapped rather than guessed at.
        $primary = strtolower(trim(explode(',', $header)[0] ?? ''));
        $parts   = preg_split('/[-_]/', $primary) ?: [];
        $country = strtoupper($parts[1] ?? '');

        return self::LOCALE_CURRENCIES[$country] ?? null;
    }

    /**
     * Change the display currency, but only to one we hold a real rate for.
     *
     * An unknown currency is refused rather than accepted and silently ignored, and
     * never converted at a guessed rate. A price is the one number on this site a
     * customer acts on.
     */
    public function setCurrency(?string $currency): bool
    {
        $currency = $currency ? strtoupper(trim($currency)) : null;

        if ($currency === null || $currency === $this->retailCurrency()) {
            Session::forget(self::CURRENCY_KEY);

            return true;
        }

        if (! $this->fx->knows($currency)) {
            return false;
        }

        Session::put(self::CURRENCY_KEY, $currency);

        return true;
    }

    public function retailCurrency(): string
    {
        return strtoupper((string) config('services.pricing.retail_currency', 'EUR'));
    }

    public function isShowingRegionalStock(): bool
    {
        return $this->region() !== null;
    }

    /**
     * The language the storefront is shown in.
     *
     * Chosen, same as currency: an unmapped language falls back to the app default
     * rather than showing a page half in a language nobody selected.
     */
    public function locale(): string
    {
        $locale = Session::get(self::LOCALE_KEY);

        if (is_string($locale) && array_key_exists($locale, $this->availableLocales())) {
            return $locale;
        }

        return array_key_exists($this->guessLocale(), $this->availableLocales())
            ? $this->guessLocale()
            : config('app.locale', 'en');
    }

    /**
     * Change the display language, but only to one the storefront actually offers.
     */
    public function setLocale(?string $locale): bool
    {
        $locale = $locale ? strtolower(trim($locale)) : null;

        if (! $locale || ! array_key_exists($locale, $this->availableLocales())) {
            return false;
        }

        Session::put(self::LOCALE_KEY, $locale);

        return true;
    }

    /** @return array<string, array{label: string, native: string, rtl: bool}> */
    public function availableLocales(): array
    {
        return (array) config('storefront.locales', []);
    }

    public function isRtl(): bool
    {
        return (bool) ($this->availableLocales()[$this->locale()]['rtl'] ?? false);
    }

    /** A first-visit guess from the browser, same reasoning as currency: cosmetic only. */
    private function guessLocale(): string
    {
        $header  = (string) $this->request->header('Accept-Language', '');
        $primary = strtolower(trim(explode(',', $header)[0] ?? ''));
        $lang    = preg_split('/[-_]/', $primary)[0] ?? '';

        return $lang !== '' ? $lang : config('app.locale', 'en');
    }
}
