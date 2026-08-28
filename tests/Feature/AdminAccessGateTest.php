<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The gate on the admin panel.
 *
 * This replaces the Breeze scaffolding tests, which asserted against `/login`,
 * `/register` and `/profile`. Those routes do not exist: `routes/auth.php` is never
 * loaded, and the panel's own login lives under a configurable secret prefix. The
 * old tests failed for the whole life of the project and covered nothing, which is
 * worse than no tests — 22 permanent failures make a real regression invisible.
 */
class AdminAccessGateTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    /**
     * The bug this replaced the scaffolding to catch.
     *
     * The middleware redirected to a literal '/login', which is not a route. Every
     * unauthenticated visitor landed on a 404 instead of the login form, and it
     * would have broken again the next time ADMIN_PREFIX changed.
     */
    public function test_an_unauthenticated_visitor_is_sent_to_the_real_login(): void
    {
        $this->get(route('admin.alerts.index'))
            ->assertRedirect(route('admin.login'));
    }

    /**
     * `/login` is the shop's, not the panel's.
     *
     * It used to 404, and the test asserted that. The storefront now has its own
     * customer login there, which is exactly where a shopper expects it. The property
     * that actually protects the panel is unchanged and is what is asserted now: the
     * conventional path is not the staff login, and cannot be used to reach the panel.
     */
    public function test_the_conventional_path_is_the_shop_login_not_the_panel(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Sign in')
            ->assertDontSee(route('admin.login'));
    }

    /**
     * A shopper account is not a way into the panel.
     *
     * They are separate guards over separate tables precisely so that a public
     * sign-up on the shop cannot become access to supplier credentials.
     */
    public function test_a_signed_in_shopper_cannot_reach_the_panel(): void
    {
        $customer = \App\Models\Customer::create([
            'name'     => 'Sam Shopper',
            'email'    => 'sam@example.test',
            'password' => 'a-long-enough-password',
        ]);

        $this->actingAs($customer, 'customer')
            ->get(route('admin.alerts.index'))
            ->assertRedirect(route('admin.login'));
    }

    /** The login form itself is reachable without signing in. */
    public function test_the_login_screen_renders(): void
    {
        $this->get(route('admin.login'))->assertOk();
    }

    public function test_an_admin_reaches_the_panel(): void
    {
        $this->actingAs($this->admin())
            ->get(route('admin.alerts.index'))
            ->assertOk();
    }

    /**
     * A signed-in non-admin is turned away rather than let through, and logged out
     * on the way so the session cannot be reused against another admin screen.
     */
    public function test_a_non_admin_is_rejected_and_logged_out(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']))
            ->get(route('admin.alerts.index'))
            ->assertRedirect(route('admin.login'));

        $this->assertGuest();
    }

    /**
     * The panel sits behind a secret prefix on purpose, so the prefix has to
     * actually apply. A route escaping it would expose the admin surface.
     */
    public function test_the_admin_panel_lives_behind_the_configured_prefix(): void
    {
        $this->assertStringContainsString(
            config('admin.prefix'),
            route('admin.dashboard', absolute: false)
        );
    }
}
