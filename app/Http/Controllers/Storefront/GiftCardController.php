<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\GiftCardService;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * DV gift cards, from the shopper's side.
 *
 * Checking a balance is deliberately open to anyone with a code, because a gift card
 * is usually held by someone who has never visited the site. Claiming one onto an
 * account is what needs a sign-in.
 */
class GiftCardController extends Controller
{
    public function __construct(
        private readonly GiftCardService $giftCards,
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {}

    public function index(Request $request): View
    {
        $customer = Auth::guard('customer')->user();

        return view('storefront.gift-cards', [
            'result' => $request->session()->get('gift_card_result'),
            'cards'  => $customer ? $this->giftCards->forCustomer($customer) : collect(),
        ] + $this->chrome());
    }

    public function check(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => 'required|string|max:40']);

        return back()->with('gift_card_result', $this->giftCards->check($validated['code']));
    }

    public function claim(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => 'required|string|max:40']);

        $card = $this->giftCards->claim($validated['code'], Auth::guard('customer')->user());

        return back()->with(
            'storefront_notice',
            $card === null
                ? 'That card could not be added. It may be spent, expired, or already on another account.'
                : 'Card '.$card->maskedCode().' added to your account.'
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
