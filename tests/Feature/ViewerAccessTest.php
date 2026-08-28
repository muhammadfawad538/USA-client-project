<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * View-only access for client review.
 *
 * Built so the platform can be shown before a phase is signed off without the
 * reviewer being able to place an order, change a price or delete a record. Hiding
 * the buttons is not enough: the routes stay reachable, so the block has to be on
 * the request.
 */
class ViewerAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 200)]);
    }

    private function viewer(): User
    {
        return User::factory()->create(['role' => User::ROLE_VIEWER]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    // ------------------------------------------------------------- reading

    public function test_a_viewer_can_reach_the_admin_panel(): void
    {
        $this->actingAs($this->viewer())
            ->get(route('admin.alerts.index'))
            ->assertOk();
    }

    public function test_a_viewer_can_see_the_dashboard(): void
    {
        $this->actingAs($this->viewer())
            ->get(route('admin.dashboard'))
            ->assertOk();
    }

    /** Every screen, not a curated subset. The point is to review the real thing. */
    public function test_a_viewer_can_open_every_admin_screen(): void
    {
        $viewer = $this->viewer();
        $blocked = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();

            if (! $name || ! str_starts_with($name, 'admin.')
                || ! in_array('GET', $route->methods(), true)
                || $route->parameterNames() !== []
                || $name === 'admin.logout') {
                continue;
            }

            $status = $this->actingAs($viewer)->get(route($name))->getStatusCode();

            if ($status >= 400) {
                $blocked[] = $name.' -> '.$status;
            }
        }

        $this->assertSame([], $blocked, "A viewer cannot open:\n  ".implode("\n  ", $blocked));
    }

    // ------------------------------------------------------------- writing

    /** The money-adjacent ones, named explicitly because they matter most. */
    public function test_a_viewer_cannot_trigger_anything_that_spends_or_publishes(): void
    {
        foreach ([
            'admin.products.import',
            'admin.products.bulk_sync.g2g',
            'admin.orders.import',
            'admin.marketplace.listings.toggle',
            'admin.markup.rules.update',
            'admin.suppliers.store',
        ] as $name) {
            $this->actingAs($this->viewer())
                ->postJson(route($name))
                ->assertForbidden();
        }
    }

    /**
     * The real guarantee, swept across every mutating route the panel has.
     *
     * Naming a handful by hand would pass while a route added next month quietly
     * let a viewer through. This asserts the property itself: if it is not a read
     * and not on the short allow list, a viewer cannot reach it.
     */
    public function test_no_write_route_anywhere_is_reachable_by_a_viewer(): void
    {
        $viewer = $this->viewer();
        $allowed = ['admin.logout'];
        $leaked  = [];
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $name    = $route->getName();
            $methods = array_diff($route->methods(), ['HEAD', 'OPTIONS']);

            if (! $name || ! str_starts_with($name, 'admin.')
                || in_array('GET', $methods, true)   // reads, and the dual-method table feeds
                || $route->parameterNames() !== []   // need a real record; covered separately
                || in_array($name, $allowed, true)) {
                continue;
            }

            $checked++;

            $status = $this->actingAs($viewer)
                ->json(reset($methods) ?: 'POST', route($name))
                ->getStatusCode();

            if ($status !== 403) {
                $leaked[] = $name.' -> '.$status;
            }
        }

        $this->assertGreaterThan(20, $checked, 'The route sweep found too few routes; it has probably stopped working');
        $this->assertSame([], $leaked, "A viewer can reach these write routes:\n  ".implode("\n  ", $leaked));
    }

    /** The refusal has to be legible to the AJAX the panel is built on. */
    public function test_the_refusal_is_json_for_an_ajax_request(): void
    {
        $this->actingAs($this->viewer())
            ->postJson(route('admin.products.import'))
            ->assertForbidden()
            ->assertJsonPath('status', false)
            ->assertJsonFragment(['message' => 'Your account has view-only access, so this change was not made.']);
    }

    /** Signing out is not a change. Someone who cannot log out is stuck. */
    public function test_a_viewer_can_still_log_out(): void
    {
        $this->actingAs($this->viewer())
            ->post(route('admin.logout'))
            ->assertRedirect();

        $this->assertGuest();
    }

    /** The tables post for paging and searching, and only read. */
    public function test_a_viewer_can_page_and_search_the_data_tables(): void
    {
        $this->actingAs($this->viewer())
            ->post(route('admin.products.data'))
            ->assertSuccessful();
    }

    // ------------------------------------------------------------- admins

    public function test_an_admin_is_unaffected(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('admin.products.import'))
            ->assertSuccessful();
    }

    // --------------------------------------------------- the review switch

    /** Read-only is the default, because that is the safe direction. */
    public function test_review_mode_defaults_to_read_only(): void
    {
        $this->assertTrue(\App\Services\ReviewMode::isReadOnly());
    }

    /**
     * The handover switch. Read-only while the client looks around, full access
     * once the build is signed off, without touching the account.
     */
    public function test_opening_the_switch_lets_a_viewer_write(): void
    {
        \App\Services\ReviewMode::set(\App\Services\ReviewMode::FULL);

        $this->actingAs($this->viewer())
            ->postJson(route('admin.products.import'))
            ->assertSuccessful();
    }

    public function test_closing_the_switch_stops_them_again(): void
    {
        \App\Services\ReviewMode::set(\App\Services\ReviewMode::FULL);
        \App\Services\ReviewMode::set(\App\Services\ReviewMode::READ_ONLY);

        $this->actingAs($this->viewer())
            ->postJson(route('admin.products.import'))
            ->assertForbidden();
    }

    /** A typo must not quietly grant write access to an outside account. */
    public function test_an_unrecognised_mode_falls_back_to_read_only(): void
    {
        \App\Services\ReviewMode::set('anything-else');

        $this->assertTrue(\App\Services\ReviewMode::isReadOnly());

        $this->actingAs($this->viewer())
            ->postJson(route('admin.products.import'))
            ->assertForbidden();
    }

    /**
     * Opening the review switch must not open the money guards. They are separate
     * questions: one is "may this person use the platform", the other is "may this
     * environment spend real money".
     */
    public function test_the_review_switch_does_not_touch_the_money_guards(): void
    {
        \App\Services\ReviewMode::set(\App\Services\ReviewMode::FULL);

        $this->assertFalse((bool) config('services.live_guard.supplier_orders'));
        $this->assertFalse((bool) config('services.live_guard.g2g_store_writes'));
    }

    /** The header must not claim view-only after the environment is opened up. */
    public function test_the_access_label_follows_the_switch(): void
    {
        $viewer = $this->viewer();

        \App\Services\ReviewMode::set(\App\Services\ReviewMode::READ_ONLY);
        $this->assertSame('View only', $viewer->accessLabel());

        \App\Services\ReviewMode::set(\App\Services\ReviewMode::FULL);
        $this->assertSame('Full access', $viewer->fresh()->accessLabel());
    }

    public function test_a_user_with_no_admin_role_still_cannot_get_in(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'customer']))
            ->get(route('admin.alerts.index'))
            ->assertRedirect(route('admin.login'));
    }
}
