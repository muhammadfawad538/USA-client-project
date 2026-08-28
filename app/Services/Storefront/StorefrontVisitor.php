<?php

namespace App\Services\Storefront;

use App\Services\CurrencyConverter;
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

    public function __construct(private readonly CurrencyConverter $fx) {}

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

        return is_string($currency) && $currency !== ''
            ? strtoupper($currency)
            : $this->retailCurrency();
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
}
