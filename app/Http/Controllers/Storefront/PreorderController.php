<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\PreorderService;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Pre-orders, from the shopper's side.
 *
 * Browsing what is coming is open to anyone; reserving needs an account, because a
 * reservation is a promise to a specific person at a specific price.
 */
class PreorderController extends Controller
{
    public function __construct(
        private readonly PreorderService $preorders,
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {}

    public function index(): View
    {
        $customer = Auth::guard('customer')->user();

        return view('storefront.preorders', [
            'products'  => $this->preorders->upcoming($this->visitor->region()),
            'preorders' => $customer ? $this->preorders->forCustomer($customer) : collect(),
        ] + $this->chrome());
    }

    public function reserve(Request $request, string $slug): RedirectResponse
    {
        $validated = $request->validate(['quantity' => 'nullable|integer|min:1|max:10']);

        $preorder = $this->preorders->reserve(
            Auth::guard('customer')->user(),
            $slug,
            (int) ($validated['quantity'] ?? 1),
        );

        return back()->with(
            'storefront_notice',
            $preorder === null
                ? 'That title cannot be reserved from where you are shopping.'
                : 'Reserved. Your price of '.number_format($preorder->total(), 2).' '.$preorder->currency.' is held until release.'
        );
    }

    public function cancel(string $reference): RedirectResponse
    {
        $cancelled = $this->preorders->cancel(Auth::guard('customer')->user(), $reference);

        return back()->with(
            'storefront_notice',
            $cancelled ? 'Reservation cancelled.' : 'That reservation could not be cancelled.'
        );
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
