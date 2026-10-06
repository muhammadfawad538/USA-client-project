<?php

namespace Tests\Feature;

use App\Mail\AccountVerificationOtp;
use App\Mail\LoginOtp;
use App\Mail\PasswordResetOtp;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Email 2FA and recovery safeguards for storefront customers — registration,
 * login, password reset, backup recovery codes, and the throttling rules
 * around all three (expiry, resend cooldown, failed-attempt lockout).
 */
class CustomerTwoFactorAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function capturedCode(string $mailableClass): string
    {
        $code = null;

        Mail::assertSent($mailableClass, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    // ----------------------------------------------------------- registration

    public function test_registration_requires_the_emailed_code_before_the_account_is_active(): void
    {
        Mail::fake();

        $this->post(route('shop.register'), [
            'name'                  => 'Sam Shopper',
            'email'                 => 'sam@example.test',
            'password'              => 'a-long-enough-password',
            'password_confirmation' => 'a-long-enough-password',
        ])->assertRedirect(route('shop.2fa.verify'));

        $customer = Customer::first();
        $this->assertNotNull($customer);
        $this->assertNull($customer->email_verified_at, 'Not verified until the code is confirmed.');
        $this->assertGuest('customer');

        Mail::assertSent(AccountVerificationOtp::class);

        $this->post(route('shop.2fa.verify'), ['code' => $this->capturedCode(AccountVerificationOtp::class)])
            ->assertRedirect(route('shop.account.recovery-codes'));

        $this->assertAuthenticatedAs($customer->fresh(), 'customer');
        $this->assertNotNull($customer->fresh()->email_verified_at);
    }

    public function test_a_fresh_registration_is_issued_eight_recovery_codes_shown_once(): void
    {
        Mail::fake();

        $this->post(route('shop.register'), [
            'name'                  => 'Sam Shopper',
            'email'                 => 'sam@example.test',
            'password'              => 'a-long-enough-password',
            'password_confirmation' => 'a-long-enough-password',
        ]);

        $this->post(route('shop.2fa.verify'), ['code' => $this->capturedCode(AccountVerificationOtp::class)]);

        $codes = session('recovery_codes_once');

        $this->assertIsArray($codes);
        $this->assertCount(8, $codes);

        foreach ($codes as $code) {
            $this->assertSame(8, strlen($code));
            $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $code);
        }

        $stored = Customer::first()->recovery_codes;
        $this->assertCount(8, $stored);
        $this->assertNull($stored[0]['used_at']);
    }

    // ----------------------------------------------------------------- login

    public function test_a_valid_login_holds_in_a_2fa_pending_state_until_the_code_is_verified(): void
    {
        Mail::fake();

        Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-long-enough-password'])
            ->assertRedirect(route('shop.2fa.verify'));

        $this->assertGuest('customer');
        Mail::assertSent(LoginOtp::class);

        // The dashboard stays out of reach mid-flow, exactly like any other guest.
        $this->get(route('shop.account'))->assertRedirect();

        $this->post(route('shop.2fa.verify'), ['code' => $this->capturedCode(LoginOtp::class)])
            ->assertRedirect(route('shop.account'));

        $this->assertAuthenticatedAs(Customer::first(), 'customer');
    }

    public function test_an_incorrect_code_does_not_sign_the_customer_in(): void
    {
        Mail::fake();

        Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        $this->post(route('shop.2fa.verify'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->assertGuest('customer');
    }

    public function test_verify_2fa_is_unreachable_with_no_pending_session(): void
    {
        $this->get(route('shop.2fa.verify'))->assertRedirect(route('shop.login'));
    }

    // -------------------------------------------------------------- recovery

    public function test_signing_in_with_a_backup_recovery_code_works_once_and_then_is_spent(): void
    {
        Mail::fake();

        $customer = Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
        $codes = app(\App\Services\Storefront\CustomerOtpService::class)->generateRecoveryCodes($customer);
        $firstCode = $codes[0];

        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        $this->post(route('shop.2fa.recovery'), ['code' => $firstCode])
            ->assertRedirect(route('shop.account'));

        $this->assertAuthenticatedAs($customer->fresh(), 'customer');
        $this->assertNotNull($customer->fresh()->recovery_codes[0]['used_at']);

        // Spent: signing out and trying the same code again must fail.
        $this->post(route('shop.logout'));
        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        $this->post(route('shop.2fa.recovery'), ['code' => $firstCode])
            ->assertSessionHasErrors('code');

        $this->assertGuest('customer');
    }

    // ---------------------------------------------------------------- expiry

    public function test_an_expired_code_is_rejected(): void
    {
        Mail::fake();

        Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        $code = $this->capturedCode(LoginOtp::class);

        Carbon::setTestNow(now()->addMinutes(11));

        $this->post(route('shop.2fa.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest('customer');
    }

    // ------------------------------------------------------------- throttling

    public function test_resend_is_blocked_within_the_60_second_cooldown_and_allowed_after(): void
    {
        Mail::fake();

        Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        Mail::assertSentTimes(LoginOtp::class, 1);

        $this->post(route('shop.2fa.resend'));
        Mail::assertSentTimes(LoginOtp::class, 1, 'A resend inside the cooldown window must not send a second email.');

        Carbon::setTestNow(now()->addSeconds(61));

        $this->post(route('shop.2fa.resend'));
        Mail::assertSentTimes(LoginOtp::class, 2, 'A resend after the cooldown has elapsed should send a new code.');
    }

    public function test_five_failed_attempts_locks_verification_for_15_minutes(): void
    {
        Mail::fake();

        Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('shop.2fa.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        }

        // The 6th attempt is locked out even with the real code.
        $realCode = $this->capturedCode(LoginOtp::class);
        $this->post(route('shop.2fa.verify'), ['code' => $realCode])->assertSessionHasErrors('code');
        $this->assertGuest('customer');

        // Past the 15-minute lockout, a freshly sent code works again.
        Carbon::setTestNow(now()->addMinutes(16));
        $this->post(route('shop.2fa.resend'));

        $this->post(route('shop.2fa.verify'), ['code' => $this->capturedCode(LoginOtp::class)])
            ->assertRedirect(route('shop.account'));

        $this->assertAuthenticatedAs(Customer::first(), 'customer');
    }

    // --------------------------------------------------------- password reset

    public function test_password_reset_requires_a_verified_code_before_the_new_password_form_is_reachable(): void
    {
        Mail::fake();

        $customer = Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'the-old-password']);

        $this->post(route('shop.password.forgot'), ['email' => 'sam@example.test'])
            ->assertRedirect(route('shop.password.verify'));

        Mail::assertSent(PasswordResetOtp::class);

        // Skipping straight to the new-password form without verifying bounces back.
        $this->get(route('shop.password.reset'))->assertRedirect(route('shop.password.forgot'));

        $this->post(route('shop.password.verify'), ['code' => $this->capturedCode(PasswordResetOtp::class)])
            ->assertRedirect(route('shop.password.reset'));

        $this->get(route('shop.password.reset'))->assertOk();

        $this->post(route('shop.password.reset'), [
            'password'              => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertRedirect(route('shop.login'));

        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-brand-new-password'])
            ->assertRedirect(route('shop.2fa.verify'));
    }

    public function test_forgot_password_does_not_reveal_whether_the_address_exists(): void
    {
        Mail::fake();

        $response = $this->post(route('shop.password.forgot'), ['email' => 'nobody@example.test']);

        $response->assertRedirect(route('shop.password.verify'));
        Mail::assertNothingSent();
    }

    // --------------------------------------------------- account security UI

    public function test_the_account_page_shows_2fa_status_and_recovery_code_count(): void
    {
        $customer = Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
        app(\App\Services\Storefront\CustomerOtpService::class)->generateRecoveryCodes($customer);

        $this->actingAs($customer, 'customer')
            ->get(route('shop.account'))
            ->assertOk()
            ->assertSee('Enabled via Email OTP')
            ->assertSee('8 of 8 unused');
    }

    public function test_regenerating_recovery_codes_invalidates_the_old_set_and_issues_a_new_one(): void
    {
        $customer = Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
        $oldCodes = app(\App\Services\Storefront\CustomerOtpService::class)->generateRecoveryCodes($customer);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.account.recovery-codes.regenerate'))
            ->assertRedirect(route('shop.account.recovery-codes'));

        $newCodes = session('recovery_codes_once');
        $this->assertIsArray($newCodes);
        $this->assertCount(8, $newCodes);
        $this->assertEmpty(array_intersect($oldCodes, $newCodes), 'A regenerated set must not reuse any old code.');

        // The old code no longer works, since regenerating replaced the whole set.
        $this->assertFalse(
            app(\App\Services\Storefront\CustomerOtpService::class)->verifyRecoveryCode($customer->fresh(), $oldCodes[0]),
        );
    }

    public function test_recovery_code_regeneration_requires_a_signed_in_shopper(): void
    {
        $this->post(route('shop.account.recovery-codes.regenerate'))->assertRedirect(route('shop.login'));
    }
}
