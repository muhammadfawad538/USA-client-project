<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email OTP + recovery codes for storefront customers.
 *
 * One shared set of columns reused for registration, login, and password
 * reset OTPs (see App\Services\Storefront\CustomerOtpService) rather than
 * three separate schemas — the expiry/cooldown/lockout rules are identical
 * for all three, and `otp_purpose` is what keeps a login code from being
 * replayed against a password-reset attempt or vice versa.
 *
 * recovery_codes is cast to `encrypted:array` on the Customer model, so the
 * column itself holds ciphertext; each individual code is also stored only
 * as a bcrypt hash inside that encrypted payload (see
 * CustomerOtpService::generateRecoveryCodes()), so even a decrypted dump of
 * this column cannot be used to sign in without brute-forcing each hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('otp_code_hash')->nullable()->after('email_verified_at');
            $table->string('otp_purpose', 20)->nullable()->after('otp_code_hash');
            $table->timestamp('otp_expires_at')->nullable()->after('otp_purpose');
            $table->timestamp('otp_last_sent_at')->nullable()->after('otp_expires_at');
            $table->unsignedTinyInteger('otp_attempts')->default(0)->after('otp_last_sent_at');
            $table->timestamp('otp_locked_until')->nullable()->after('otp_attempts');
            $table->text('recovery_codes')->nullable()->after('otp_locked_until');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn([
                'otp_code_hash', 'otp_purpose', 'otp_expires_at', 'otp_last_sent_at',
                'otp_attempts', 'otp_locked_until', 'recovery_codes',
            ]);
        });
    }
};
