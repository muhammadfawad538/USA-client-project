<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\BasketService;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The basket.
 *
 * Every route here re-checks what the shopper may buy rather than trusting the form
 * that was posted. A page can be left open across a region change, and a basket is
 * the last place the catalogue rules should stop applying.
 */
class BasketController extends Controller
{
    public function __construct(
        private readonly BasketService $basket,
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {}

    public function show(): View
    {
        $cart = $this->basket->current();

        return view('storefront.basket', [
            'cart'          => $cart,
            'problems'      => $this->basket->problems($cart),
            'navCategories' => StoreCategory::storefrontCategories(),
            'shopRegions'   => app(\App\Services\Storefront\StorefrontCatalog::class)->availableRegions(),
            'activeRegion'  => $this->visitor->region(),
            'activeCurrency' => $this->visitor->currency(),
            'retailCurrency' => $this->visitor->retailCurrency(),
            'priceFormatter' => $this->prices,
        ]);
    }

    public function add(Request $request, string $slug): RedirectResponse
    {
        $validated = $request->validate(['quantity' => 'nullable|integer|min:1|max:20']);

        $item = $this->basket->add($slug, (int) ($validated['quantity'] ?? 1));

        return $item === null
            ? back()->with('storefront_notice', 'That product cannot be added from where you are shopping.')
            : redirect()->route('shop.basket')->with('storefront_notice', 'Added to your vault.');
    }

    public function addBundle(Bundle $bundle): RedirectResponse
    {
        $items = $this->basket->addBundle($bundle);

        return $items === null
            ? back()->with('storefront_notice', 'That bundle is no longer available.')
            : redirect()->route('shop.basket')->with('storefront_notice', 'Added to your vault.');
    }

    public function update(Request $request, int $item): RedirectResponse
    {
        $validated = $request->validate(['quantity' => 'required|integer|min:0|max:20']);

        $this->basket->updateQuantity($item, (int) $validated['quantity']);

        return back()->with('storefront_notice', 'Basket updated.');
    }

    public function remove(int $item): RedirectResponse
    {
        $this->basket->remove($item);

        return back()->with('storefront_notice', 'Removed.');
    }
}
