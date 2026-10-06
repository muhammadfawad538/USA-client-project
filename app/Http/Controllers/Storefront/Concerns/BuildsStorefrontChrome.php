<?php

namespace App\Http\Controllers\Storefront\Concerns;

use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;

/**
 * What every storefront page needs in its layout — the same shape
 * AccountController::chrome() builds, shared here rather than duplicated so
 * TwoFactorController and PasswordResetController (both new, alongside
 * AccountController) don't each keep their own copy.
 */
trait BuildsStorefrontChrome
{
    private function chrome(): array
    {
        $visitor = app(StorefrontVisitor::class);
        $prices  = app(StorefrontPrice::class);

        return [
            'navCategories'  => StoreCategory::storefrontCategories(),
            'shopRegions'    => app(StorefrontCatalog::class)->availableRegions(),
            'activeRegion'   => $visitor->region(),
            'activeCurrency' => $visitor->currency(),
            'retailCurrency' => $visitor->retailCurrency(),
            'priceFormatter' => $prices,
        ];
    }
}
