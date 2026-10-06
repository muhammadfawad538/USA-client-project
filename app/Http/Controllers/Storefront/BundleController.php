<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\View\View;

/**
 * Promotional bundles, browsing only — open to anyone, same reasoning as the
 * pre-orders listing: nothing here is bought yet, so there is nothing to sign
 * in for.
 */
class BundleController extends Controller
{
    public function __construct(
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {
    }

    public function index(): View
    {
        return view('storefront.bundles', [
            'bundles' => Bundle::active()->with('items.product')->orderBy('name')->get(),
        ] + $this->chrome());
    }

    private function chrome(): array
    {
        return [
            'navCategories'  => StoreCategory::storefrontCategories(),
            'shopRegions'    => app(\App\Services\Storefront\StorefrontCatalog::class)->availableRegions(),
            'activeRegion'   => $this->visitor->region(),
            'activeCurrency' => $this->visitor->currency(),
            'retailCurrency' => $this->visitor->retailCurrency(),
            'priceFormatter' => $this->prices,
        ];
    }
}
