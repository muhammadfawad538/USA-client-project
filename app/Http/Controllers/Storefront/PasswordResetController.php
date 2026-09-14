<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Storefront\Concerns\BuildsStorefrontChrome;
use App\Models\Customer;
use App\Services\Storefront\CustomerOtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Forgot/reset password for storefront customers — did not exist before
 * this (there was no password broker configured for the `customers`
 * table). OTP-based rather than a mailed reset link, to reuse
 * CustomerOtpService's expiry/cooldown/lockout rules instead of a second,
 * separate mechanism.
 *
 * Three session-gated steps, each one only reachable after the previous:
 * customer_password_reset.customer_id (email submitted, code sent) ->
 * customer_password_reset.verified_customer_id (code confirmed) -> the new
 * password form. Skipping straight to the form without a verified id
 * bounces back to the start.
 */
class PasswordResetController extends Controller
{
    use BuildsStorefrontChrome;

    public function __construct(private readonly CustomerOtpService $otp) {}

    public function showForgot(): View
    {
        return view('storefront.auth.forgot-password', $this->chrome());
    }

    public function sendOtp(Request $request): RedirectResponse
    {
        $request->validate(['email' => 'required|email']);

        $customer = Customer::where('email', $request->string('email'))->first();

        // Same response whether or not the address exists, so this form
        // cannot be used to enumerate registered emails — the notice below
        // is worded to match regardless.
        if ($customer) {
            try {
                $this->otp->send($customer, CustomerOtpService::PURPOSE_PASSWORD_RESET);
            } catch (\RuntimeException) {
                // Cooldown still active from an earlier request — they
                // already have an unexpired code sitting in their inbox.
            }

            $request->session()->put('customer_password_reset.customer_id', $customer->id);
        }

        return redirect()->route('shop.password.verify')
            ->with('storefront_notice', __('If that address has an account, a code has been sent to it.'));
    }

    public function showVerify(Request $request): View|RedirectResponse
    {
        $customer = $this->pendingCustomer($request);

        if ($customer === null) {
            return redirect()->route('shop.password.forgot');
        }

        return view('storefront.auth.reset-password-verify', [
            'resendIn'    => $this->otp->secondsUntilResendAllowed($customer),
            'maskedEmail' => CustomerOtpService::maskEmail($customer->email),
        ] + $this->chrome());
    }

    public function resend(Request $request): RedirectResponse
    {
        $customer = $this->pendingCustomer($request);
        abort_unless($customer !== null, 419);

        try {
            $this->otp->send($customer, CustomerOtpService::PURPOSE_PASSWORD_RESET);
        } catch (\RuntimeException) {
            // Cooldown still active — the view already shows it.
        }

        return back();
    }

    public function verify(Request $request): RedirectResponse
    {
        $request->validate(['code' => 'required|string']);

        $customer = $this->pendingCustomer($request);
        abort_unless($customer !== null, 419);

        if (! $this->otp->verify($customer, CustomerOtpService::PURPOSE_PASSWORD_RESET, $request->string('code'))) {
            throw ValidationException::withMessages([
                'code' => $this->otp->isLocked($customer)
                    ? __('Too many failed attempts. Try again in :minutes minute(s).', ['minutes' => (int) ceil($this->otp->lockedSecondsRemaining($customer) / 60)])
                    : __('That code is incorrect or has expired.'),
            ]);
        }

        // The new-password form is reachable only via this verified id — the
        // unverified pending id above is deliberately dropped, not reused.
        $request->session()->forget('customer_password_reset.customer_id');
        $request->session()->put('customer_password_reset.verified_customer_id', $customer->id);

        return redirect()->route('shop.password.reset');
    }

    public function showReset(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has('customer_password_reset.verified_customer_id')) {
            return redirect()->route('shop.password.forgot');
        }

        return view('storefront.auth.reset-password', $this->chrome());
    }

    public function reset(Request $request): RedirectResponse
    {
        $id       = $request->session()->get('customer_password_reset.verified_customer_id');
        $customer = $id ? Customer::find($id) : null;

        abort_unless($customer !== null, 419);

        $validated = $request->validate(['password' => 'required|string|min:10|confirmed']);

        // The 'hashed' cast on Customer::password hashes this on save.
        $customer->forceFill(['password' => $validated['password']])->save();

        $request->session()->forget('customer_password_reset.verified_customer_id');

        return redirect()->route('shop.login')
            ->with('storefront_notice', __('Your password has been reset. Sign in with your new password.'));
    }

    private function pendingCustomer(Request $request): ?Customer
    {
        $id = $request->session()->get('customer_password_reset.customer_id');

        return $id ? Customer::find($id) : null;
    }
}
