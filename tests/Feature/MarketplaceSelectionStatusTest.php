<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Backs the "Enable G2G"/"Enable G2A" header checkboxes reflecting the true
 * state of the whole selection, not just whatever is rendered on the current
 * page -- a selection can span far more products than one page shows toggles
 * for.
 */
class MarketplaceSelectionStatusTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function product(): Product
    {
        $n = Product::count() + 1;

        return Product::create(['slug' => 'product-'.$n, 'name' => 'Product '.$n]);
    }

    private function selectionStatus(array $ids)
    {
        return $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.selectionStatus'), ['product_ids' => $ids]);
    }

    public function test_it_reports_full_enablement_when_every_selected_product_is_enabled(): void
    {
        $products = [$this->product(), $this->product()];
        foreach ($products as $p) {
            MarketplaceListing::create(['product_id' => $p->id, 'marketplace' => 'g2g', 'is_enabled' => true]);
        }

        $this->selectionStatus(array_map(fn ($p) => $p->id, $products))
            ->assertOk()
            ->assertJson(['total' => 2, 'g2g_enabled' => 2, 'g2a_enabled' => 0]);
    }

    public function test_it_reports_a_mixed_count_when_only_some_are_enabled(): void
    {
        $enabled = $this->product();
        $disabled = $this->product();
        MarketplaceListing::create(['product_id' => $enabled->id, 'marketplace' => 'g2g', 'is_enabled' => true]);

        $this->selectionStatus([$enabled->id, $disabled->id])
            ->assertOk()
            ->assertJson(['total' => 2, 'g2g_enabled' => 1]);
    }

    public function test_it_reports_zero_when_none_of_the_selection_is_enabled(): void
    {
        $products = [$this->product(), $this->product(), $this->product()];

        $this->selectionStatus(array_map(fn ($p) => $p->id, $products))
            ->assertOk()
            ->assertJson(['total' => 3, 'g2g_enabled' => 0, 'g2a_enabled' => 0]);
    }

    /** The two marketplaces must never bleed into each other's count. */
    public function test_g2g_and_g2a_are_counted_independently(): void
    {
        $onlyG2g = $this->product();
        $onlyG2a = $this->product();
        MarketplaceListing::create(['product_id' => $onlyG2g->id, 'marketplace' => 'g2g', 'is_enabled' => true]);
        MarketplaceListing::create(['product_id' => $onlyG2a->id, 'marketplace' => 'g2a', 'is_enabled' => true]);

        $this->selectionStatus([$onlyG2g->id, $onlyG2a->id])
            ->assertOk()
            ->assertJson(['total' => 2, 'g2g_enabled' => 1, 'g2a_enabled' => 1]);
    }

    // ----------------------------------------------------------------------
    // The exact scenarios the bulk push buttons on the Listings page react
    // to (see refreshPushButtons() in index.blade.php): this endpoint's
    // counts are the only data that logic depends on, and this project has
    // no JS test runner, so these are deliberately the same shapes spelled
    // out for the push-button behaviour, verified at their actual source.
    // ----------------------------------------------------------------------

    /** A single G2G-enabled product: a "Push Selected to G2G" button and nothing else is what the counts must support. */
    public function test_a_single_g2g_enabled_product_reports_g2g_only(): void
    {
        $product = $this->product();
        MarketplaceListing::create(['product_id' => $product->id, 'marketplace' => 'g2g', 'is_enabled' => true]);

        $this->selectionStatus([$product->id])
            ->assertOk()
            ->assertJson(['total' => 1, 'g2g_enabled' => 1, 'g2a_enabled' => 0]);
    }

    /** A single G2A-enabled product: a "Push Selected to G2A" button and nothing else. */
    public function test_a_single_g2a_enabled_product_reports_g2a_only(): void
    {
        $product = $this->product();
        MarketplaceListing::create(['product_id' => $product->id, 'marketplace' => 'g2a', 'is_enabled' => true]);

        $this->selectionStatus([$product->id])
            ->assertOk()
            ->assertJson(['total' => 1, 'g2g_enabled' => 0, 'g2a_enabled' => 1]);
    }

    /** Several products, all G2G-enabled: the G2G button only. */
    public function test_multiple_products_all_g2g_enabled_reports_full_g2g_only(): void
    {
        $products = [$this->product(), $this->product(), $this->product()];
        foreach ($products as $p) {
            MarketplaceListing::create(['product_id' => $p->id, 'marketplace' => 'g2g', 'is_enabled' => true]);
        }

        $this->selectionStatus(array_map(fn ($p) => $p->id, $products))
            ->assertOk()
            ->assertJson(['total' => 3, 'g2g_enabled' => 3, 'g2a_enabled' => 0]);
    }

    /** Several products, all G2A-enabled: the G2A button only. */
    public function test_multiple_products_all_g2a_enabled_reports_full_g2a_only(): void
    {
        $products = [$this->product(), $this->product(), $this->product()];
        foreach ($products as $p) {
            MarketplaceListing::create(['product_id' => $p->id, 'marketplace' => 'g2a', 'is_enabled' => true]);
        }

        $this->selectionStatus(array_map(fn ($p) => $p->id, $products))
            ->assertOk()
            ->assertJson(['total' => 3, 'g2g_enabled' => 0, 'g2a_enabled' => 3]);
    }

    /**
     * A mixed selection where every product is enabled for BOTH marketplaces
     * at once -- both buttons apply simultaneously, each a genuine, safe,
     * non-ambiguous action (the server scopes each push to its own
     * marketplace's enabled subset regardless).
     */
    public function test_products_enabled_for_both_marketplaces_report_both_as_full(): void
    {
        $products = [$this->product(), $this->product()];
        foreach ($products as $p) {
            MarketplaceListing::create(['product_id' => $p->id, 'marketplace' => 'g2g', 'is_enabled' => true]);
            MarketplaceListing::create(['product_id' => $p->id, 'marketplace' => 'g2a', 'is_enabled' => true]);
        }

        $this->selectionStatus(array_map(fn ($p) => $p->id, $products))
            ->assertOk()
            ->assertJson(['total' => 2, 'g2g_enabled' => 2, 'g2a_enabled' => 2]);
    }

    /**
     * A mixed selection where some products are enabled for neither
     * marketplace: both counts stay below total, which is exactly the
     * "some, not all" shape the header checkboxes already render as
     * indeterminate -- the push buttons read the same counts and show
     * correctly too (G2G for the 1 that qualifies, G2A for the other).
     */
    public function test_a_mixed_selection_with_some_products_enabled_for_neither_marketplace(): void
    {
        $g2gOnly = $this->product();
        $g2aOnly = $this->product();
        $neither = $this->product();
        MarketplaceListing::create(['product_id' => $g2gOnly->id, 'marketplace' => 'g2g', 'is_enabled' => true]);
        MarketplaceListing::create(['product_id' => $g2aOnly->id, 'marketplace' => 'g2a', 'is_enabled' => true]);

        $this->selectionStatus([$g2gOnly->id, $g2aOnly->id, $neither->id])
            ->assertOk()
            ->assertJson(['total' => 3, 'g2g_enabled' => 1, 'g2a_enabled' => 1]);
    }
}
