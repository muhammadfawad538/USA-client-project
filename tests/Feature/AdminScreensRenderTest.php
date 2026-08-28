<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Every admin screen renders.
 *
 * Written after finding `/pricing-rules` returning a 500 for the whole life of the
 * project: its controller pointed at a view nobody ever created. Nothing linked to
 * it, so nobody clicked it, so nobody found it.
 *
 * This walks every parameterless admin GET route and fails on a 500. It is not a
 * substitute for testing what a screen does, but "does it come up at all" is the
 * class of breakage that otherwise reaches the client first.
 */
class AdminScreensRenderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Routes intentionally excluded, with the reason.
     *
     * Keep this list short and justified. Anything added here stops being covered.
     */
    private const SKIP = [
        // Logs the admin out, so every route visited after it would be a redirect.
        'admin.logout',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Any screen reaching for a supplier gets a stubbed answer rather than a
        // real call, so this suite can never touch a supplier or the marketplace.
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 200)]);
    }

    /** @return iterable<string> */
    private function adminGetRoutes(): iterable
    {
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();

            if (! $name || ! str_starts_with($name, 'admin.')) {
                continue;
            }

            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            // Routes needing an id would only be exercised with fabricated data,
            // which tests the fixture rather than the screen.
            if ($route->parameterNames() !== []) {
                continue;
            }

            if (in_array($name, self::SKIP, true)) {
                continue;
            }

            yield $name;
        }
    }

    public function test_no_admin_screen_returns_a_server_error(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $broken = [];
        $checked = 0;

        foreach ($this->adminGetRoutes() as $name) {
            $checked++;

            $response = $this->actingAs($admin)->get(route($name));

            if ($response->getStatusCode() >= 500) {
                $broken[] = $name.' -> '.$response->getStatusCode();
            }
        }

        $this->assertGreaterThan(10, $checked, 'The route scan found almost nothing; it has probably stopped working');

        $this->assertSame([], $broken, "These admin screens return a server error:\n  ".implode("\n  ", $broken));
    }

    /**
     * The dashboard specifically, because it was the one screen no test could reach.
     *
     * Its queries used MONTH() and DAY(), which are MySQL functions absent from
     * SQLite, so it threw under test while working in production. That gap is why a
     * 500 there would have been found by the client rather than by us.
     */
    public function test_the_dashboard_renders_on_any_database(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.dashboard'))
            ->assertOk();
    }
}
