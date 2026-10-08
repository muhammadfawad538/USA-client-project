<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The client's second Listings requirement: "Filter: enabled and non-enabled
 * making non enabled items to be easily found."
 *
 * Two new, independent query params -- marketplace (g2g|g2a) and enablement
 * (all|enabled|not_enabled) -- rather than overloading the existing
 * "listed=" filter, which keeps meaning exactly what it already does (see
 * MarketplaceListingsController::filteredProductsQuery()'s own comment). The
 * query-level filtering itself is covered end to end, including both
 * marketplaces and the ignored-by-default behaviour, in
 * MarketplaceListingFilteredIdsTest -- this file covers the index page's own
 * rendering: the two selects reflecting the current choice, and pagination
 * carrying them forward.
 */
class MarketplaceListingEnablementFilterTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function product(array $overrides = []): Product
    {
        $n = Product::count() + 1;

        return Product::create(array_merge(['slug' => 'product-'.$n, 'name' => 'Product '.$n], $overrides));
    }

    private function listing(Product $product, string $marketplace, bool $enabled): MarketplaceListing
    {
        return MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => $marketplace,
            'is_enabled'  => $enabled,
        ]);
    }

    private function visit(array $query = [])
    {
        return $this->actingAs($this->admin())
            ->get(route('admin.marketplace.listings.index', $query));
    }

    /**
     * The exact regression requested: one dataset with mixed G2G/G2A
     * enablement, checked against Enabled, Not enabled, and All for both
     * marketplaces in a single test, against the real paginated index()
     * response (not just the query builder in isolation).
     */
    public function test_the_full_index_page_reflects_enabled_not_enabled_and_all_for_both_marketplaces(): void
    {
        $g2gOnly = $this->product(['name' => 'G2G Only Product']);
        $this->listing($g2gOnly, 'g2g', true);

        $g2aOnly = $this->product(['name' => 'G2A Only Product']);
        $this->listing($g2aOnly, 'g2a', true);

        $both = $this->product(['name' => 'Both Enabled Product']);
        $this->listing($both, 'g2g', true);
        $this->listing($both, 'g2a', true);

        $neither = $this->product(['name' => 'Neither Enabled Product']);

        $disabledForG2g = $this->product(['name' => 'Explicitly Disabled For G2G']);
        $this->listing($disabledForG2g, 'g2g', false);

        // G2G + Enabled: only products with an enabled G2G row.
        $html = $this->visit(['marketplace' => 'g2g', 'enablement' => 'enabled'])->assertOk()->getContent();
        foreach (['G2G Only Product', 'Both Enabled Product'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        foreach (['G2A Only Product', 'Neither Enabled Product', 'Explicitly Disabled For G2G'] as $name) {
            $this->assertStringNotContainsString($name, $html);
        }

        // G2G + Not enabled: everything except the two with an enabled G2G row.
        $html = $this->visit(['marketplace' => 'g2g', 'enablement' => 'not_enabled'])->assertOk()->getContent();
        foreach (['G2A Only Product', 'Neither Enabled Product', 'Explicitly Disabled For G2G'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        foreach (['G2G Only Product', 'Both Enabled Product'] as $name) {
            $this->assertStringNotContainsString($name, $html);
        }

        // G2A + Enabled / Not enabled: the independent mirror for G2A.
        $html = $this->visit(['marketplace' => 'g2a', 'enablement' => 'enabled'])->assertOk()->getContent();
        foreach (['G2A Only Product', 'Both Enabled Product'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
        foreach (['G2G Only Product', 'Neither Enabled Product', 'Explicitly Disabled For G2G'] as $name) {
            $this->assertStringNotContainsString($name, $html);
        }

        // Marketplace = All (unset): every product shows regardless of enablement.
        $html = $this->visit()->assertOk()->getContent();
        foreach (['G2G Only Product', 'G2A Only Product', 'Both Enabled Product', 'Neither Enabled Product', 'Explicitly Disabled For G2G'] as $name) {
            $this->assertStringContainsString($name, $html);
        }
    }

    public function test_g2g_enabled_shows_only_g2g_enabled_products(): void
    {
        $enabled = $this->product(['name' => 'Enabled Product']);
        $this->listing($enabled, 'g2g', true);

        $notEnabled = $this->product(['name' => 'Not Enabled Product']);
        $this->listing($notEnabled, 'g2g', false);

        $this->visit(['marketplace' => 'g2g', 'enablement' => 'enabled'])
            ->assertOk()
            ->assertSee('Enabled Product')
            ->assertDontSee('Not Enabled Product');
    }

    public function test_g2g_not_enabled_shows_the_opposite(): void
    {
        $enabled = $this->product(['name' => 'Enabled Product']);
        $this->listing($enabled, 'g2g', true);

        $neverListed = $this->product(['name' => 'Never Listed Product']);

        $this->visit(['marketplace' => 'g2g', 'enablement' => 'not_enabled'])
            ->assertOk()
            ->assertDontSee('Enabled Product')
            ->assertSee('Never Listed Product');
    }

    public function test_g2a_enabled_and_not_enabled_are_scoped_to_g2a_only(): void
    {
        $g2gEnabled = $this->product(['name' => 'G2G Enabled Product']);
        $this->listing($g2gEnabled, 'g2g', true);

        $g2aEnabled = $this->product(['name' => 'G2A Enabled Product']);
        $this->listing($g2aEnabled, 'g2a', true);

        $this->visit(['marketplace' => 'g2a', 'enablement' => 'enabled'])
            ->assertOk()
            ->assertSee('G2A Enabled Product')
            ->assertDontSee('G2G Enabled Product');

        $this->visit(['marketplace' => 'g2a', 'enablement' => 'not_enabled'])
            ->assertOk()
            ->assertDontSee('G2A Enabled Product')
            ->assertSee('G2G Enabled Product');
    }

    /**
     * Marketplace = All + Enablement = Enabled: products enabled on G2G OR
     * G2A -- either marketplace qualifies, not just one specific one.
     */
    public function test_marketplace_all_with_enabled_matches_either_marketplace(): void
    {
        $g2gEnabled = $this->product(['name' => 'G2G Enabled Product']);
        $this->listing($g2gEnabled, 'g2g', true);

        $g2aEnabled = $this->product(['name' => 'G2A Enabled Product']);
        $this->listing($g2aEnabled, 'g2a', true);

        $neither = $this->product(['name' => 'Neither Enabled Product']);

        $html = $this->visit(['enablement' => 'enabled'])->assertOk()->getContent();

        $this->assertStringContainsString('G2G Enabled Product', $html);
        $this->assertStringContainsString('G2A Enabled Product', $html);
        $this->assertStringNotContainsString('Neither Enabled Product', $html);
    }

    /**
     * Marketplace = All + Enablement = Not enabled: products not enabled on
     * G2G AND not enabled on G2A -- excluded the moment either one is on.
     */
    public function test_marketplace_all_with_not_enabled_excludes_anything_enabled_on_either_marketplace(): void
    {
        $g2gEnabled = $this->product(['name' => 'G2G Enabled Product']);
        $this->listing($g2gEnabled, 'g2g', true);

        $g2aEnabled = $this->product(['name' => 'G2A Enabled Product']);
        $this->listing($g2aEnabled, 'g2a', true);

        $neither = $this->product(['name' => 'Neither Enabled Product']);

        $html = $this->visit(['enablement' => 'not_enabled'])->assertOk()->getContent();

        $this->assertStringNotContainsString('G2G Enabled Product', $html);
        $this->assertStringNotContainsString('G2A Enabled Product', $html);
        $this->assertStringContainsString('Neither Enabled Product', $html);
    }

    public function test_the_default_view_has_no_enablement_constraint(): void
    {
        $enabled = $this->product(['name' => 'Enabled Product']);
        $this->listing($enabled, 'g2g', true);

        $notEnabled = $this->product(['name' => 'Not Enabled Product']);

        $this->visit()
            ->assertOk()
            ->assertSee('Enabled Product')
            ->assertSee('Not Enabled Product');
    }

    /** The two selects must reflect whatever was actually chosen, same as supplier/category/region already do. */
    public function test_the_selects_reflect_the_current_choice(): void
    {
        $html = $this->visit(['marketplace' => 'g2a', 'enablement' => 'not_enabled'])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('<option value="g2a" selected', $html);
        $this->assertStringContainsString('<option value="not_enabled" selected', $html);
    }

    /** The existing "listed=" filter must keep meaning exactly what it already does, unaffected by the new selects. */
    public function test_the_existing_listed_filter_is_unaffected(): void
    {
        $g2gListing = $this->product(['name' => 'On G2G Product']);
        $this->listing($g2gListing, 'g2g', true);

        $other = $this->product(['name' => 'Not On G2G Product']);

        $this->visit(['listed' => 'g2g'])
            ->assertOk()
            ->assertSee('On G2G Product')
            ->assertDontSee('Not On G2G Product');
    }

    /** Pagination links must carry the new filters forward, the same way every other active filter on this screen already does. */
    public function test_pagination_preserves_the_enablement_filter(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $product = $this->product(['name' => "G2G Filler {$i}"]);
            $this->listing($product, 'g2g', true);
        }

        $response = $this->visit(['marketplace' => 'g2g', 'enablement' => 'enabled'])
            ->assertOk();

        $response->assertSee('marketplace=g2g', false);
        $response->assertSee('enablement=enabled', false);
    }
}
