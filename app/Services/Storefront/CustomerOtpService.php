<?php

namespace App\Services\Storefront;

use App\Mail\AccountVerificationOtp;
use App\Mail\LoginOtp;
use App\Mail\PasswordResetOtp;
use App\Models\Customer;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Email OTP + recovery codes for storefront customers.
 *
 * One shared mechanism (the otp_* columns on `customers`) is reused across
 * registration, login, and password reset rather than three separate
 * schemas, since the expiry/cooldown/lockout rules are identical for all
 * three — `purpose` is what stops a code issued for one flow being replayed
 * against another. Only the email wording differs, which is what the three
 * Mailables below are for.
 */
class CustomerOtpService
{
    public const PURPOSE_REGISTRATION = 'registration';
    public const PURPOSE_LOGIN = 'login';
    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    private const EXPIRES_AFTER_MINUTES = 10;
    private const RESEND_COOLDOWN_SECONDS = 60;
    private const MAX_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;
    private const RECOVERY_CODE_COUNT = 8;
    private const RECOVERY_CODE_LENGTH = 8;

    /**
     * Masks an email address for display on a verification page — enough
     * left visible to recognise the account is yours, not enough to be
     * useful to anyone reading over a shoulder. "awaisaslam668@gmail.com"
     * becomes "aw*********68@gmail.com".
     */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        if ($domain === '') {
            return $email;
        }

        $length = strlen($local);

        $masked = match (true) {
            $length <= 2 => str_repeat('*', $length),
            $length <= 4 => $local[0].str_repeat('*', $length - 1),
            default      => substr($local, 0, 2).str_repeat('*', $length - 4).substr($local, -2),
        };

        return "{$masked}@{$domain}";
    }

    /** Seconds still to wait before another code may be sent, or 0 if one can be sent right now. */
    public function secondsUntilResendAllowed(Customer $customer): int
    {
        if (! $customer->otp_last_sent_at) {
            return 0;
        }

        return max(0, self::RESEND_COOLDOWN_SECONDS - $customer->otp_last_sent_at->diffInSeconds(now()));
    }

    /**
     * Generates a fresh 6-digit code, stores only its hash, and emails the
     * plaintext. A fresh send also clears any earlier lockout for this
     * purpose — a new code is a new chance, not more tries against the old
     * one.
     *
     * @throws RuntimeException if the 60-second resend cooldown hasn't elapsed yet.
     */
    public function send(Customer $customer, string $purpose): void
    {
        if ($this->secondsUntilResendAllowed($customer) > 0) {
            throw new RuntimeException('Please wait before requesting another code.');
        }

        $code = (string) random_int(100000, 999999);

        $customer->forceFill([
            'otp_code_hash'    => Hash::make($code),
            'otp_purpose'      => $purpose,
            'otp_expires_at'   => now()->addMinutes(self::EXPIRES_AFTER_MINUTES),
            'otp_last_sent_at' => now(),
            'otp_attempts'     => 0,
            'otp_locked_until' => null,
        ])->save();

        Mail::to($customer->email)->send(match ($purpose) {
            self::PURPOSE_REGISTRATION   => new AccountVerificationOtp($code),
            self::PURPOSE_LOGIN          => new LoginOtp($code),
            self::PURPOSE_PASSWORD_RESET => new PasswordResetOtp($code),
            default => throw new InvalidArgumentException("Unknown OTP purpose [{$purpose}]."),
        });
    }

    /** Whether verification attempts are currently locked out for this customer. */
    public function isLocked(Customer $customer): bool
    {
        return $customer->otp_locked_until !== null && $customer->otp_locked_until->isFuture();
    }

    public function lockedSecondsRemaining(Customer $customer): int
    {
        return $this->isLocked($customer) ? now()->diffInSeconds($customer->otp_locked_until) : 0;
    }

    /**
     * Verifies a submitted 6-digit code against the given purpose. A wrong
     * code, an expired one, a purpose mismatch, and being locked out are
     * all just "false" here — only isLocked() distinguishes a lockout, for
     * the form's error message to explain why.
     */
    public function verify(Customer $customer, string $purpose, string $code): bool
    {
        if ($this->isLocked($customer)) {
            return false;
        }

        $valid = $customer->otp_code_hash !== null
            && $customer->otp_purpose === $purpose
            && $customer->otp_expires_at !== null
            && $customer->otp_expires_at->isFuture()
            && Hash::check($code, $customer->otp_code_hash);

        return $valid ? $this->consumeOnSuccess($customer) : $this->registerFailedAttempt($customer);
    }

    /**
     * Verifies a submitted backup recovery code, marking it spent on
     * success. Subject to the same attempt lockout as verify() — a
     * recovery code is a permanent bypass, which is exactly why it must
     * not be brute-forceable either.
     */
    public function verifyRecoveryCode(Customer $customer, string $code): bool
    {
        if ($this->isLocked($customer)) {
            return false;
        }

        $codes = $customer->recovery_codes ?? [];
        $code  = strtoupper(trim($code));

        foreach ($codes as $index => $entry) {
            if (($entry['used_at'] ?? null) === null && Hash::check($code, $entry['hash'] ?? '')) {
                $codes[$index]['used_at'] = now()->toIso8601String();
                $customer->forceFill(['recovery_codes' => $codes])->save();

                return $this->consumeOnSuccess($customer);
            }
        }

        return $this->registerFailedAttempt($customer);
    }

    /**
     * A fresh set of 8 single-use recovery codes, replacing any existing
     * set. Returns the plaintext codes — shown to the customer exactly
     * once by the caller, since only bcrypt hashes of them are kept here on.
     *
     * @return array<int, string>
     */
    public function generateRecoveryCodes(Customer $customer): array
    {
        $plaintext = [];
        $stored    = [];

        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $plain = Str::upper(Str::random(self::RECOVERY_CODE_LENGTH));

            $plaintext[] = $plain;
            $stored[]    = ['hash' => Hash::make($plain), 'used_at' => null];
        }

        $customer->forceFill(['recovery_codes' => $stored])->save();

        return $plaintext;
    }

    private function consumeOnSuccess(Customer $customer): bool
    {
        $customer->forceFill([
            'otp_code_hash'    => null,
            'otp_purpose'      => null,
            'otp_expires_at'   => null,
            'otp_attempts'     => 0,
            'otp_locked_until' => null,
        ])->save();

        return true;
    }

    private function registerFailedAttempt(Customer $customer): bool
    {
        $attempts = $customer->otp_attempts + 1;

        $customer->forceFill([
            'otp_attempts'     => $attempts,
            'otp_locked_until' => $attempts >= self::MAX_ATTEMPTS
                ? now()->addMinutes(self::LOCKOUT_MINUTES)
                : $customer->otp_locked_until,
        ])->save();

        return false;
    }
}
