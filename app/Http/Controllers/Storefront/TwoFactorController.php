<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\BuildsStorefrontChrome;
use App\Models\Customer;
use App\Services\Storefront\BasketService;
use App\Services\Storefront\CustomerOtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The OTP challenge that sits between a valid register()/login() submission
 * (AccountController) and an actual authenticated customer session — see
 * AccountController::startTwoFactorChallenge() for where the pending state
 * in the session comes from.
 */
class TwoFactorController extends Controller
{
    use BuildsStorefrontChrome;

    public function __construct(
        private readonly CustomerOtpService $otp,
        private readonly BasketService $basket,
    ) {}

    public function show(Request $request): View
    {
        $customer = $this->pendingCustomer($request);

        return view('storefront.auth.verify-2fa', [
            'resendIn'    => $this->otp->secondsUntilResendAllowed($customer),
            'locked'      => $this->otp->isLocked($customer),
            'lockedFor'   => $this->otp->lockedSecondsRemaining($customer),
            'context'     => $request->session()->get('customer_2fa.purpose'),
            'maskedEmail' => CustomerOtpService::maskEmail($customer->email),
        ] + $this->chrome());
    }

    public function verify(Request $request): RedirectResponse
    {
        $request->validate(['code' => 'required|string']);

        $customer = $this->pendingCustomer($request);
        $purpose  = $request->session()->get('customer_2fa.purpose');

        if (! $this->otp->verify($customer, $purpose, $request->string('code'))) {
            throw ValidationException::withMessages(['code' => $this->invalidCodeMessage($customer)]);
        }

        return $this->completeVerification($request, $customer, $purpose);
    }

    public function showRecovery(Request $request): View
    {
        $this->pendingCustomer($request);

        return view('storefront.auth.verify-recovery-code', $this->chrome());
    }

    public function verifyRecovery(Request $request): RedirectResponse
    {
        $request->validate(['code' => 'required|string']);

        $customer = $this->pendingCustomer($request);
        $purpose  = $request->session()->get('customer_2fa.purpose');

        if (! $this->otp->verifyRecoveryCode($customer, $request->string('code'))) {
            throw ValidationException::withMessages([
                'code' => $this->otp->isLocked($customer)
                    ? __('Too many failed attempts. Try again in :minutes minute(s).', ['minutes' => (int) ceil($this->otp->lockedSecondsRemaining($customer) / 60)])
                    : __('That recovery code is invalid or has already been used.'),
            ]);
        }

        return $this->completeVerification($request, $customer, $purpose);
    }

    public function resend(Request $request): RedirectResponse
    {
        $customer = $this->pendingCustomer($request);
        $purpose  = $request->session()->get('customer_2fa.purpose');

        try {
            $this->otp->send($customer, $purpose);
        } catch (\RuntimeException) {
            // Cooldown still active — the view already shows the remaining
            // seconds, so there's nothing further to tell the visitor here.
        }

        return back();
    }

    /** The recovery codes generated right after a fresh registration verifies — shown once. */
    public function showRecoveryCodesOnce(): View
    {
        return view('storefront.account.recovery-codes', $this->chrome());
    }

    /**
     * Issued from the account page's Security & 2FA section. Replaces the
     * whole set — every old code stops working, the same as
     * completeVerification() does for a fresh registration — and reuses the
     * one-time display view, since a regenerated code is just as unrepeatable
     * as the original set.
     */
    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $customer = $request->user('customer');

        $request->session()->flash('recovery_codes_once', $this->otp->generateRecoveryCodes($customer));

        return redirect()->route('shop.account.recovery-codes');
    }

    private function pendingCustomer(Request $request): Customer
    {
        // The customer.2fa.pending middleware already guarantees this id is
        // present and belongs to a route reached mid-flow; abort_unless is a
        // second, cheap guard against the id having since been deleted.
        $customer = Customer::find($request->session()->get('customer_2fa.customer_id'));

        abort_unless($customer !== null, 419);

        return $customer;
    }

    private function invalidCodeMessage(Customer $customer): string
    {
        if (! $this->otp->isLocked($customer)) {
            return __('That code is incorrect or has expired.');
        }

        return __('Too many failed attempts. Try again in :minutes minute(s).', [
            'minutes' => (int) ceil($this->otp->lockedSecondsRemaining($customer) / 60),
        ]);
    }

    private function completeVerification(Request $request, Customer $customer, string $purpose): RedirectResponse
    {
        $remember = (bool) $request->session()->pull('customer_2fa.remember', false);
        $request->session()->forget(['customer_2fa.customer_id', 'customer_2fa.purpose']);

        $freshRegistration = $purpose === CustomerOtpService::PURPOSE_REGISTRATION;

        if ($freshRegistration) {
            $customer->forceFill(['email_verified_at' => now()])->save();
        }

        Auth::guard('customer')->login($customer, $remember);
        $request->session()->regenerate();

        // Whatever they had in the basket before signing in/up comes with them.
        $this->basket->adoptSessionCart($customer);

        if ($freshRegistration) {
            // Flashed, not stored: this is the only time these plaintext
            // codes exist outside their bcrypt hashes, so the recovery-codes
            // view has exactly one request to show them.
            $request->session()->flash('recovery_codes_once', $this->otp->generateRecoveryCodes($customer));

            return redirect()->route('shop.account.recovery-codes');
        }

        return redirect()->route('shop.account')->with('storefront_notice', __('Signed in.'));
    }
}
