<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The bulk push button on the Marketplace Listings screen.
 *
 * It used to be fixed to "Push Selected to G2G" regardless of context. A
 * first fix tied it to the page's "listed=" filter instead, which broke the
 * normal case: the sidebar's own link into this screen never sets that
 * filter, so the button vanished on the one view admins actually land on.
 *
 * It is now driven entirely by what is actually selected (client-side, via
 * the existing selectionStatus endpoint's g2g_enabled/g2a_enabled counts —
 * see refreshPushButtons() in the page's own script), not by the page
 * filter. Both buttons are therefore always present in the markup, for
 * every filter, starting hidden (`d-none`); JS shows whichever one(s) apply
 * once products are selected. A server-rendered feature test can only
 * verify that structure is correct and filter-independent — the actual
 * show/hide behaviour itself is exercised by hand/browser, since this
 * project has no JS test runner.
 */
class MarketplaceListingsBulkPushButtonTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function visit(?string $filter = null)
    {
        return $this->actingAs($this->admin())
            ->get(route('admin.marketplace.listings.index', $filter ? ['listed' => $filter] : []));
    }

    /** @return array<string, array{0: ?string}> */
    public static function everyFilter(): array
    {
        return [
            'no filter (the sidebar link)' => [null],
            'listed=all'                   => ['all'],
            'listed=g2g'                   => ['g2g'],
            'listed=g2a'                   => ['g2a'],
        ];
    }

    #[DataProvider('everyFilter')]
    public function test_both_push_buttons_are_always_present_hidden_by_default(?string $filter): void
    {
        $this->visit($filter)
            ->assertOk()
            ->assertSee('Push Selected to G2G')
            ->assertSee('Push Selected to G2A')
            ->assertSee('id="bulkSyncG2G"', false)
            ->assertSee('id="bulkSyncG2A"', false)
            ->assertSee('data-marketplace="g2g"', false)
            ->assertSee('data-marketplace="g2a"', false);
    }

    #[DataProvider('everyFilter')]
    public function test_both_buttons_start_with_the_hidden_class_regardless_of_filter(?string $filter): void
    {
        $content = $this->visit($filter)->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/class="[^"]*d-none[^"]*"\s+id="bulkSyncG2G"/',
            $content,
            'bulkSyncG2G must start hidden -- JS decides when to reveal it, not Blade.'
        );
        $this->assertMatchesRegularExpression(
            '/class="[^"]*d-none[^"]*"\s+id="bulkSyncG2A"/',
            $content,
            'bulkSyncG2A must start hidden -- JS decides when to reveal it, not Blade.'
        );
    }

    /** The page's own script must read selection status and react to it -- not the "listed=" query. */
    public function test_the_page_wires_push_button_visibility_to_selection_status_not_the_filter(): void
    {
        $content = $this->visit('all')->assertOk()->getContent();

        $this->assertStringContainsString('refreshPushButtons', $content);
        $this->assertStringContainsString('selectionStatusUrl', $content);
        $this->assertStringContainsString('bulk-sync-btn', $content);
    }
}
