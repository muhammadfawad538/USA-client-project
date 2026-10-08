<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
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

    // ------------------------------------------------- enablement filter
    //
    // The client's second Listings requirement: find products (not) enabled
    // for one specific marketplace. filteredIds() shares the exact same
    // filteredProductsQuery() the index page itself uses, so these prove the
    // filter reaches "Select All Pages" automatically -- there is no separate
    // code path to keep in sync.

    private function listing(Product $product, string $marketplace, bool $enabled): MarketplaceListing
    {
        return MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => $marketplace,
            'is_enabled'  => $enabled,
        ]);
    }

    private function filteredIds(array $query = []): array
    {
        return $this->actingAs($this->admin())
            ->getJson(route('admin.marketplace.listings.filteredIds', $query))
            ->assertOk()
            ->json('product_ids');
    }

    public function test_g2g_enabled_returns_only_g2g_enabled_products(): void
    {
        $enabled = $this->product();
        $this->listing($enabled, 'g2g', true);

        $disabled = $this->product();
        $this->listing($disabled, 'g2g', false);

        $neverListed = $this->product();

        $this->assertEqualsCanonicalizing(
            [$enabled->id],
            $this->filteredIds(['marketplace' => 'g2g', 'enablement' => 'enabled'])
        );
    }

    /** "Not enabled" must catch both a disabled row and no row at all -- the thing "listed=none" cannot do per-marketplace. */
    public function test_g2g_not_enabled_returns_products_with_a_disabled_row_or_no_row_at_all(): void
    {
        $enabled = $this->product();
        $this->listing($enabled, 'g2g', true);

        $disabled = $this->product();
        $this->listing($disabled, 'g2g', false);

        $neverListed = $this->product();

        $this->assertEqualsCanonicalizing(
            [$disabled->id, $neverListed->id],
            $this->filteredIds(['marketplace' => 'g2g', 'enablement' => 'not_enabled'])
        );
    }

    public function test_g2a_enabled_returns_only_g2a_enabled_products(): void
    {
        $enabled = $this->product();
        $this->listing($enabled, 'g2a', true);

        $disabled = $this->product();
        $this->listing($disabled, 'g2a', false);

        $this->assertEqualsCanonicalizing(
            [$enabled->id],
            $this->filteredIds(['marketplace' => 'g2a', 'enablement' => 'enabled'])
        );
    }

    public function test_g2a_not_enabled_returns_products_with_a_disabled_row_or_no_row_at_all(): void
    {
        $enabled = $this->product();
        $this->listing($enabled, 'g2a', true);

        $disabled = $this->product();
        $this->listing($disabled, 'g2a', false);

        $neverListed = $this->product();

        $this->assertEqualsCanonicalizing(
            [$disabled->id, $neverListed->id],
            $this->filteredIds(['marketplace' => 'g2a', 'enablement' => 'not_enabled'])
        );
    }

    /** Enabled for G2G must say nothing about G2A, and vice versa -- the two marketplaces must never bleed into each other. */
    public function test_the_two_marketplaces_are_scoped_independently(): void
    {
        $g2gOnly = $this->product();
        $this->listing($g2gOnly, 'g2g', true);

        $g2aOnly = $this->product();
        $this->listing($g2aOnly, 'g2a', true);

        $this->assertEqualsCanonicalizing([$g2gOnly->id], $this->filteredIds(['marketplace' => 'g2g', 'enablement' => 'enabled']));
        $this->assertEqualsCanonicalizing([$g2aOnly->id], $this->filteredIds(['marketplace' => 'g2a', 'enablement' => 'enabled']));
        $this->assertEqualsCanonicalizing([$g2aOnly->id], $this->filteredIds(['marketplace' => 'g2g', 'enablement' => 'not_enabled']));
        $this->assertEqualsCanonicalizing([$g2gOnly->id], $this->filteredIds(['marketplace' => 'g2a', 'enablement' => 'not_enabled']));
    }

    /**
     * Marketplace = All must NOT ignore the Enablement select -- it applies
     * across both marketplaces at once: "Enabled" = enabled on G2G OR G2A,
     * "Not enabled" = not enabled on either one. Only no `enablement` param
     * at all (defaulting to 'all') applies no constraint.
     */
    public function test_marketplace_all_with_enabled_matches_either_marketplace(): void
    {
        $g2gOnly = $this->product();
        $this->listing($g2gOnly, 'g2g', true);

        $g2aOnly = $this->product();
        $this->listing($g2aOnly, 'g2a', true);

        $both = $this->product();
        $this->listing($both, 'g2g', true);
        $this->listing($both, 'g2a', true);

        $neither = $this->product();

        $this->assertEqualsCanonicalizing(
            [$g2gOnly->id, $g2aOnly->id, $both->id],
            $this->filteredIds(['enablement' => 'enabled'])
        );
    }

    /** The mirror case: "Not enabled" with Marketplace = All means not enabled on either marketplace. */
    public function test_marketplace_all_with_not_enabled_excludes_anything_enabled_on_either_marketplace(): void
    {
        $g2gOnly = $this->product();
        $this->listing($g2gOnly, 'g2g', true);

        $g2aOnly = $this->product();
        $this->listing($g2aOnly, 'g2a', true);

        $both = $this->product();
        $this->listing($both, 'g2g', true);
        $this->listing($both, 'g2a', true);

        $neither = $this->product();
        $disabledBoth = $this->product();
        $this->listing($disabledBoth, 'g2g', false);
        $this->listing($disabledBoth, 'g2a', false);

        $this->assertEqualsCanonicalizing(
            [$neither->id, $disabledBoth->id],
            $this->filteredIds(['enablement' => 'not_enabled'])
        );
    }

    /** No enablement param at all still defaults to 'all' -- no constraint, same as before this change. */
    public function test_no_enablement_param_at_all_applies_no_constraint(): void
    {
        $ids = [$this->product()->id, $this->product()->id];
        $this->listing(Product::find($ids[0]), 'g2g', true);

        $this->assertEqualsCanonicalizing($ids, $this->filteredIds([]));
        $this->assertEqualsCanonicalizing($ids, $this->filteredIds(['enablement' => 'all']));
    }

    /** enablement=all with a marketplace chosen is also a no-op -- "All" really means no constraint. */
    public function test_enablement_all_with_a_marketplace_chosen_applies_no_constraint(): void
    {
        $ids = [$this->product()->id, $this->product()->id];
        $this->listing(Product::find($ids[0]), 'g2g', true);

        $this->assertEqualsCanonicalizing($ids, $this->filteredIds(['marketplace' => 'g2g', 'enablement' => 'all']));
    }

    /** An unrecognised marketplace/enablement value must fall back to the default (no constraint), never error or guess. */
    /**
     * An unrecognised marketplace value falls back to "All" -- which, now
     * that Enablement applies with Marketplace=All too, still enforces a
     * real constraint (across both G2G and G2A) rather than becoming a
     * no-op. An unrecognised enablement value falls back to 'all' (no
     * constraint), regardless of marketplace. Neither ever errors or guesses
     * at the value given.
     */
    public function test_an_unrecognised_filter_value_falls_back_to_the_default(): void
    {
        $enabled = $this->product();
        $this->listing($enabled, 'g2g', true);
        $notEnabled = $this->product();

        // Unrecognised marketplace ("eneba") -> falls back to "All", so
        // Enablement=enabled still matches via the cross-both reading.
        $this->assertEqualsCanonicalizing(
            [$enabled->id],
            $this->filteredIds(['marketplace' => 'eneba', 'enablement' => 'enabled'])
        );

        // Unrecognised enablement ("bogus") -> falls back to 'all', so no
        // constraint at all, regardless of marketplace.
        $this->assertEqualsCanonicalizing(
            [$enabled->id, $notEnabled->id],
            $this->filteredIds(['marketplace' => 'g2g', 'enablement' => 'bogus'])
        );
    }

    /** Combines with the existing filters as a plain AND, same as supplier/category/region already do with each other. */
    public function test_enablement_combines_with_an_existing_filter(): void
    {
        $match = $this->product(['store_category' => 'gift_cards']);
        $this->listing($match, 'g2g', true);

        $otherCategory = $this->product(['store_category' => 'game_keys']);
        $this->listing($otherCategory, 'g2g', true);

        $this->assertEqualsCanonicalizing(
            [$match->id],
            $this->filteredIds(['category' => 'gift_cards', 'marketplace' => 'g2g', 'enablement' => 'enabled'])
        );
    }
}
