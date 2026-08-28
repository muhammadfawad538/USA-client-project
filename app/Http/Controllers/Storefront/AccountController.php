<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\BasketService;
use App\Services\Storefront\LoyaltyLedger;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Shopper accounts.
 *
 * Deliberately its own guard and its own table, away from staff. The storefront takes
 * public sign-ups, and a shopper who shares a table with the people holding supplier
 * credentials is one policy mistake away from seeing them.
 */
class AccountController extends Controller
{
    public function __construct(
        private readonly BasketService $basket,
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
        private readonly LoyaltyLedger $loyalty,
    ) {}

    public function showRegister(): View
    {
        return view('storefront.account.register', $this->chrome());
    }

    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:120',
            'email'    => 'required|email|max:191|unique:customers,email',
            'password' => 'required|string|min:10|confirmed',
        ]);

        $customer = Customer::create($validated + [
            'region'   => $this->visitor->region(),
            'currency' => $this->visitor->currency(),
        ]);

        Auth::guard('customer')->login($customer);
        $request->session()->regenerate();

        // Whatever they had in the basket before signing up comes with them.
        $this->basket->adoptSessionCart($customer);

        return redirect()->route('shop.account')->with('storefront_notice', 'Welcome to DigVault.');
    }

    public function showLogin(): View
    {
        return view('storefront.account.login', $this->chrome());
    }

    public function login(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        if (! Auth::guard('customer')->attempt($validated, $request->boolean('remember'))) {
            // One message for both a wrong password and an unknown address, so this
            // form cannot be used to find out who has an account here.
            throw ValidationException::withMessages(['email' => 'Those details do not match an account.']);
        }

        $request->session()->regenerate();

        $this->basket->adoptSessionCart(Auth::guard('customer')->user());

        return redirect()->route('shop.account');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('customer')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('shop.home');
    }

    public function dashboard(): View
    {
        return view('storefront.account.index', [
            'customer' => Auth::guard('customer')->user(),
            'cart'     => $this->basket->current(),
        ] + $this->chrome());
    }

    /**
     * DV Gold.
     *
     * Balance, what it is worth, where the next tier sits, and the movements behind
     * it. The history is shown rather than just the total because points are money to
     * a customer, and "where did my points go" is the first question support will get.
     */
    public function loyalty(): View
    {
        $customer = Auth::guard('customer')->user();

        return view('storefront.account.loyalty', [
            'customer'      => $customer,
            'balance'       => $this->loyalty->balance($customer),
            'value'         => $this->loyalty->value($customer),
            'standing'      => $this->loyalty->standing($customer),
            'expiringSoon'  => $this->loyalty->expiringSoon($customer),
            'history'       => $this->loyalty->history($customer),
        ] + $this->chrome());
    }

    /** What the storefront layout needs on every page. */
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
