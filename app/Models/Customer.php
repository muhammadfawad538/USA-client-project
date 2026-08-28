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

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password'          => 'hashed',
    ];

    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }
}
