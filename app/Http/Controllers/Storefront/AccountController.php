<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\BasketService;
use App\Services\Storefront\CustomerOtpService;
use App\Services\Storefront\LoyaltyLedger;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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
        private readonly CustomerOtpService $otp,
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

        // Not logged in yet: the account exists but sits unverified until the
        // OTP just emailed is confirmed at /verify-2fa — see TwoFactorController.
        return $this->startTwoFactorChallenge($request, $customer, CustomerOtpService::PURPOSE_REGISTRATION, false);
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

        $customer = Customer::where('email', $validated['email'])->first();

        // One message for both a wrong password and an unknown address, so this
        // form cannot be used to find out who has an account here. Checked with
        // Hash::check rather than Auth::attempt(), since attempt() would log the
        // session in immediately — every valid login now has to clear the OTP
        // step first.
        if (! $customer || ! Hash::check($validated['password'], $customer->password)) {
            throw ValidationException::withMessages(['email' => 'Those details do not match an account.']);
        }

        return $this->startTwoFactorChallenge($request, $customer, CustomerOtpService::PURPOSE_LOGIN, $request->boolean('remember'));
    }

    /**
     * Common tail of register()/login(): stash the pending customer id/
     * purpose/remember-me flag in the session, email the OTP, and send the
     * visitor to /verify-2fa — actually signing in happens only once
     * TwoFactorController::verify() confirms the code.
     */
    private function startTwoFactorChallenge(Request $request, Customer $customer, string $purpose, bool $remember): RedirectResponse
    {
        // New authority (a pending sign-in) is about to live in this session,
        // so it gets a fresh id first — the same reasoning Auth::login()
        // itself regenerates on, just one step earlier here.
        $request->session()->regenerate();

        $request->session()->put([
            'customer_2fa.customer_id' => $customer->id,
            'customer_2fa.purpose'     => $purpose,
            'customer_2fa.remember'    => $remember,
        ]);

        try {
            $this->otp->send($customer, $purpose);
        } catch (\RuntimeException) {
            // The 60-second resend cooldown is per-customer, not per-purpose
            // (e.g. a password-reset code was just requested seconds ago) —
            // rather than fail the login/registration outright, send them to
            // /verify-2fa anyway; the resend button there is already built
            // to respect whatever cooldown remains.
        }

        return redirect()->route('shop.2fa.verify');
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
        $customer = Auth::guard('customer')->user();
        $codes    = $customer->recovery_codes ?? [];

        return view('storefront.account.index', [
            'customer'                => $customer,
            'cart'                    => $this->basket->current(),
            'recoveryCodesTotal'      => count($codes),
            'recoveryCodesRemaining'  => collect($codes)->filter(fn (array $c) => ($c['used_at'] ?? null) === null)->count(),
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
            'milestones'    => LoyaltyLedger::milestones(),
        ] + $this->chrome());
    }

    /**
     * Redeem one of the fixed DV Gold milestones (500/1000/2000 points) for store
     * credit.
     *
     * The request carries only which milestone was chosen -- never a points amount
     * or a credit amount of its own. `in:` enforces that against the exact published
     * milestone keys, so a tampered "points=501" or "points=-500" never reaches the
     * service at all. The customer is always the one from the authenticated guard,
     * never a value the browser could supply.
     */
    public function redeemLoyalty(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'points' => ['required', 'integer', 'in:'.implode(',', array_keys(LoyaltyLedger::milestones()))],
        ]);

        $customer = Auth::guard('customer')->user();
        $credit   = $this->loyalty->redeemMilestone($customer, (int) $validated['points']);

        if ($credit === null) {
            return back()->with('storefront_notice', "You don't have enough points for that yet.");
        }

        return back()->with('storefront_notice', sprintf(
            '%s points redeemed for %s %s store credit.',
            number_format($validated['points']),
            number_format($credit->amount, 2),
            $credit->currency
        ));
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
