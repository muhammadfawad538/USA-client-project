<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\ProductRequest;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * "Ask us for something we do not stock."
 *
 * The client asked for this on 28 Aug. A shopper who cannot find what they came for
 * normally just leaves, and this is the only way the catalogue ever hears about it.
 */
class ProductRequestController extends Controller
{
    public function __construct(
        private readonly StorefrontCatalog $catalogue,
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {}

    public function create(): View
    {
        return view('storefront.request-product', $this->shared());
    }

    public function store(Request $request): RedirectResponse
    {
        /*
         * Throttled by address. The form takes no login and writes to a table staff
         * read, so without this it is an open invitation to fill that table with
         * rubbish.
         */
        $key = 'product-request:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, maxAttempts: 5)) {
            return back()
                ->withInput()
                ->withErrors(['product' => 'That is a lot of requests at once. Try again in a few minutes.']);
        }

        $data = $request->validate([
            'product'  => ['required', 'string', 'min:2', 'max:180'],
            'platform' => ['nullable', 'string', 'max:60'],
            'region'   => ['nullable', 'string', 'max:60'],
            'notes'    => ['nullable', 'string', 'max:1000'],
            'email'    => ['nullable', 'email', 'max:180'],
        ]);

        RateLimiter::hit($key, decaySeconds: 600);

        ProductRequest::create($data + [
            'status' => 'new',
            'ip'     => $request->ip(),
        ]);

        return redirect()
            ->route('shop.request-product')
            ->with('requested', $data['product']);
    }

    /** The same shared data every storefront page needs for its chrome. */
    private function shared(): array
    {
        return [
            'navCategories'  => StoreCategory::storefrontCategories(),
            'shopRegions'    => $this->catalogue->availableRegions(),
            'activeRegion'   => $this->visitor->region(),
            'activeCurrency' => $this->visitor->currency(),
            'retailCurrency' => $this->visitor->retailCurrency(),
            'priceFormatter' => $this->prices,
        ];
    }
}
