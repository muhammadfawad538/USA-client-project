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
}
