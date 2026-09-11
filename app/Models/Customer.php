<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Someone who shops on the storefront.
 *
 * A separate model and a separate guard from `User`, which is staff. The client asked
 * for the storefront to be its own environment, and keeping shoppers out of the staff
 * table means a mistake in a policy cannot hand a shopper the supplier credentials.
 */
class Customer extends Authenticatable
{
    protected $fillable = ['name', 'email', 'password', 'region', 'currency'];

    // otp_code_hash and recovery_codes are system-managed (see
    // App\Services\Storefront\CustomerOtpService) and never mass-assigned,
    // but hidden here too so neither ever serializes into a response.
    protected $hidden = ['password', 'remember_token', 'otp_code_hash', 'recovery_codes'];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password'          => 'hashed',
        'otp_expires_at'    => 'datetime',
        'otp_last_sent_at'  => 'datetime',
        'otp_locked_until'  => 'datetime',
        // Encrypted at rest, on top of each individual code inside it only
        // ever being stored as a one-way hash — see CustomerOtpService.
        'recovery_codes'    => 'encrypted:array',
    ];

    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }
}
