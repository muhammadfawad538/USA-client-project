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
    /** Quick-fill amounts shown as buttons; a shopper can still type any amount within the bounds below. */
    public const PRESET_AMOUNTS = [5, 10, 20, 50];

    public const MIN_AMOUNT = 5;

    public const MAX_AMOUNT = 500;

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

    public function purchaseForm(): View
    {
        return view('storefront.gift-cards-purchase', [
            'presets' => self::PRESET_AMOUNTS,
        ] + $this->chrome());
    }

    public function purchase(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'amount'          => 'required|numeric|min:'.self::MIN_AMOUNT.'|max:'.self::MAX_AMOUNT,
            'recipient_name'  => 'required|string|max:120',
            'recipient_email' => 'required|email|max:191',
            'message'         => 'nullable|string|max:500',
        ]);

        $this->giftCards->purchaseForRecipient(
            Auth::guard('customer')->user(),
            round((float) $validated['amount'], 2),
            $this->visitor->retailCurrency(),
            $validated['recipient_name'],
            $validated['recipient_email'],
            $validated['message'] ?? null,
        );

        return redirect()->route('shop.gift-cards.purchase')->with(
            'storefront_notice',
            __(':name will receive their gift card by email shortly.', ['name' => $validated['recipient_name']])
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
