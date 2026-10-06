<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Select all filtered" on the marketplace listings screen.
 *
 * Added so ~9,000 Keybin keys and ~6,000 Zendit cards can be selected for a bulk
 * push without walking 25-row pages by hand. It must return every id the current
 * filters match, not just a page of them, and it must never return an id the
 * filters excluded.
 */
class MarketplaceListingFilteredIdsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function product(array $overrides = []): Product
    {
        $n = Product::count() + 1;

        return Product::create(array_merge([
            'slug' => 'product-'.$n,
            'name' => 'Product '.$n,
        ], $overrides));
    }

    public function test_it_returns_every_matching_id_beyond_a_single_page(): void
    {
        $ids = [];
        for ($i = 0; $i < 40; $i++) {
            $ids[] = $this->product(['store_category' => 'gift_cards'])->id;
        }
        $this->product(['store_category' => 'game_keys']); // must not appear

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.marketplace.listings.filteredIds', ['category' => 'gift_cards']))
            ->assertOk();

        $this->assertSame(40, $response->json('count'));
        $this->assertEqualsCanonicalizing($ids, $response->json('product_ids'));
    }

    public function test_a_search_filter_narrows_the_result(): void
    {
        $match = $this->product(['name' => 'Steam Wallet 10 USD']);
        $this->product(['name' => 'Xbox Gift Card 10 USD']);

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.marketplace.listings.filteredIds', ['q' => 'Steam']))
            ->assertOk();

        $this->assertSame([$match->id], $response->json('product_ids'));
    }

    public function test_no_filters_returns_every_product_not_a_blind_default(): void
    {
        $ids = [$this->product()->id, $this->product()->id];

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.marketplace.listings.filteredIds'))
            ->assertOk();

        // No filter applied means the filter matched everything, same as the index
        // screen showing every product with no filter chosen -- the endpoint does
        // not invent a restriction the index page itself would not also apply.
        $this->assertEqualsCanonicalizing($ids, $response->json('product_ids'));
    }
}
