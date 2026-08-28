<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'google2fa_secret', 'google2fa_enabled'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /** Full access to the admin panel. */
    public const ROLE_ADMIN = 'admin';

    /**
     * Can see everything, can change nothing.
     *
     * Added so the client can review the platform before signing off a phase
     * without any risk of placing an order or editing a price while looking around.
     */
    public const ROLE_VIEWER = 'viewer';

    /**
     * Storefront support.
     *
     * The client's ask: staff who handle customer tickets, refunds and replacements
     * "in an authorized and limited access environment". They reach the support queue
     * and nothing else — not supplier credentials, not pricing, not listings. That is
     * the whole point of the role, so it is enforced by what the panel lets them open
     * rather than by asking them not to look.
     */
    public const ROLE_SUPPORT = 'support';

    public function isSupport(): bool
    {
        return $this->role === self::ROLE_SUPPORT;
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isViewer(): bool
    {
        return $this->role === self::ROLE_VIEWER;
    }

    /** Whether this account may reach the admin panel at all. */
    public function canAccessAdminPanel(): bool
    {
        return $this->isAdmin() || $this->isViewer() || $this->isSupport();
    }

    /**
     * Whether this account may see the trading side: suppliers, pricing, listings,
     * orders, settings.
     *
     * Support staff may not. It is the difference between someone who answers
     * customers and someone who can see what we pay for stock, and the client asked
     * for exactly that separation.
     */
    public function canAccessTradingScreens(): bool
    {
        return ! $this->isSupport();
    }

    /** How the account's access should be described on screen. */
    public function accessLabel(): string
    {
        // A viewer's label follows the review-mode switch, so the header never
        // claims someone is read-only after the environment has been opened up.
        return $this->isViewer() ? \App\Services\ReviewMode::label() : 'Full access';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}