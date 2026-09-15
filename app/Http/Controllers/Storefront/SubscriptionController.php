<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Subscription;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\StoreCreditLedger;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Vault subscriptions, from the shopper's side.
 *
 * Browsing the tiers is open, same reasoning as pre-orders: subscribing needs an
 * account, because it is billing a specific person. No payment gateway is wired
 * up yet (see SubscriptionService) — subscribe() here only changes state.
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly StoreCreditLedger $storeCredit,
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {
    }

    /** The three tiers, open to anyone. */
    public function pricing(): View
    {
        $customer = Auth::guard('customer')->user();

        return view('storefront.subscriptions', [
            'tiers'  => config('subscriptions.tiers'),
            'active' => $customer ? $this->subscriptions->activeSubscription($customer) : null,
        ] + $this->chrome());
    }

    public function subscribe(Request $request, string $tier): RedirectResponse
    {
        $customer = Auth::guard('customer')->user();

        if ($this->subscriptions->isActive($customer)) {
            return back()->with('storefront_notice', 'You already have an active subscription. Cancel it before starting another.');
        }

        $subscription = $this->subscriptions->subscribe($customer, $tier);

        return redirect()->route('shop.account.subscription')->with(
            'storefront_notice',
            'Welcome to '.($subscription->perks()['name'] ?? ucfirst($tier)).'.'
        );
    }

    /**
     * The dashboard section: active tier, period, claimable perks, store credit.
     */
    public function dashboard(): View
    {
        $customer     = Auth::guard('customer')->user();
        $subscription = $this->subscriptions->activeSubscription($customer);

        return view('storefront.account.subscription', [
            'customer'          => $customer,
            'subscription'      => $subscription,
            'perks'             => $this->subscriptions->perksFor($customer),
            'storeCreditBalance' => $this->storeCredit->balance($customer, $this->visitor->retailCurrency()),
            'tiers'             => config('subscriptions.tiers'),
            'claimedGiftCard'   => session('subscription_gift_card_claim'),
        ] + $this->chrome());
    }

    public function cancel(Subscription $subscription): RedirectResponse
    {
        $this->authorizeOwnership($subscription, Auth::guard('customer')->user());

        $this->subscriptions->cancel($subscription);

        return redirect()->route('shop.account.subscription')->with('storefront_notice', 'Your subscription has been cancelled. Any credit or points you have already earned remain on your account.');
    }

    /**
     * Claim the tier's one-time DV Gift Card perk. The code is shown once, on
     * the redirect back — see GiftCardService::issue().
     */
    public function claimGiftCard(Subscription $subscription): RedirectResponse
    {
        $this->authorizeOwnership($subscription, Auth::guard('customer')->user());

        $issued = $this->subscriptions->claimGiftCard($subscription);

        if ($issued === null) {
            return redirect()->route('shop.account.subscription')
                ->with('storefront_notice', 'There is no gift card left to claim on this subscription.');
        }

        return redirect()->route('shop.account.subscription')->with('subscription_gift_card_claim', [
            'code'    => $issued['code'],
            'amount'  => (float) $issued['card']->initial_balance,
            'currency' => $issued['card']->currency,
        ]);
    }

    private function authorizeOwnership(Subscription $subscription, Customer $customer): void
    {
        abort_unless($subscription->customer_id === $customer->id, 403);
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
