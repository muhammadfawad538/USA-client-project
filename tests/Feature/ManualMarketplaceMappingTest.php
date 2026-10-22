<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2AJob;
use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceMatchReview;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Mapping a product to a marketplace by hand.
 *
 * This is the primary route to G2G, not a fallback. G2G lists only a thousand brands
 * per service, so Aircash, Paysafecard and Netflix cannot be found by listing at all,
 * and G2G abbreviates besides — NFLX for Netflix — which no name scoring maps
 * reliably. An operator has to be able to pin a product the automatic matcher will
 * never see, and pin the attributes that decide how it lists.
 */
class ManualMarketplaceMappingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function product(string $name = 'Netflix 25 EUR EU'): Product
    {
        return Product::create([
            'slug'           => str($name)->slug()->value(),
            'name'           => $name,
            'price_incl_vat' => 25.00,
            'price_currency' => 'eur',
        ]);
    }

    private function save(array $payload)
    {
        return $this->actingAs($this->admin())
            ->postJson(route('admin.match.reviews.override.store'), $payload);
    }

    // ------------------------------------------------- mapping the unreachable

    /**
     * The case the client raised. Netflix is on G2G as NFLX, past the listing cap,
     * so there is no candidate to choose from. Typing the id in must still work.
     */
    public function test_a_product_can_be_mapped_to_an_id_that_was_never_a_candidate(): void
    {
        $product = $this->product();

        $this->save([
            'product_id'       => $product->id,
            'g2g_product_id'   => 'nflx-eur-25-eu',
            'g2g_product_name' => 'NFLX Gift Card EUR 25 (EU)',
        ])->assertOk()->assertJsonPath('status', true);

        $override = MarketplaceProductOverride::sole();

        $this->assertSame('nflx-eur-25-eu', $override->g2g_product_id);
        $this->assertSame(MarketplaceProductOverride::METHOD_PRODUCT_ID, $override->match_method);
    }

    /**
     * G2A and Eneba match on a text search rather than an exact id, so a mapping
     * has to be able to record a search term and no id at all.
     */
    public function test_a_product_can_be_mapped_by_search_term_for_the_text_matching_marketplaces(): void
    {
        $product = $this->product();

        $this->save([
            'marketplace' => 'g2a',
            'product_id'  => $product->id,
            'search_term' => 'Netflix Gift Card 25 EUR',
        ])->assertOk();

        $override = MarketplaceProductOverride::sole();

        $this->assertSame('g2a', $override->marketplace);
        $this->assertSame(MarketplaceProductOverride::METHOD_SEARCH, $override->match_method);
        $this->assertSame('Netflix Gift Card 25 EUR', $override->search_term);
    }

    /** One or the other is required; a mapping that says nothing maps nothing. */
    public function test_a_mapping_needs_either_an_id_or_a_search_term(): void
    {
        $this->save(['product_id' => $this->product()->id])
            ->assertStatus(422);
    }

    // -------------------------------------------------------- locked attributes

    /** The four the client named, set explicitly rather than inferred. */
    public function test_category_region_platform_and_value_can_be_locked(): void
    {
        $product = $this->product();

        $this->save([
            'product_id'            => $product->id,
            'g2g_product_id'        => 'nflx-eur-25-eu',
            'locked_category'       => 'Gift Cards',
            'locked_region'         => 'EU',
            'locked_platform'       => 'Netflix',
            'locked_value'          => 25.00,
            'locked_value_currency' => 'eur',
        ])->assertOk();

        $override = MarketplaceProductOverride::sole();

        $this->assertSame('Gift Cards', $override->locked_category);
        $this->assertSame('EU', $override->locked_region);
        $this->assertSame('Netflix', $override->locked_platform);
        $this->assertSame('25.00', (string) $override->locked_value);
        $this->assertSame('EUR', $override->locked_value_currency, 'Currency is normalised');

        $this->assertTrue($override->hasLockedAttributes());
        $this->assertCount(5, $override->lockedAttributes());
    }

    /** Attributes nobody pinned stay unset, so the live catalogue still supplies them. */
    public function test_unset_attributes_are_not_locked(): void
    {
        $this->save([
            'product_id'      => $this->product()->id,
            'g2g_product_id'  => 'x-1',
            'locked_region'   => 'EU',
        ])->assertOk();

        $override = MarketplaceProductOverride::sole();

        $this->assertSame(['region' => 'EU'], $override->lockedAttributes());
    }

    // ------------------------------------------------------ per marketplace

    /** The same product maps differently on each marketplace. */
    public function test_a_product_can_hold_a_different_mapping_per_marketplace(): void
    {
        $product = $this->product();

        $this->save(['marketplace' => 'g2g', 'product_id' => $product->id, 'g2g_product_id' => 'nflx-eu-25'])->assertOk();
        $this->save(['marketplace' => 'g2a', 'product_id' => $product->id, 'search_term' => 'Netflix 25 EUR'])->assertOk();

        $this->assertSame(2, MarketplaceProductOverride::where('product_id', $product->id)->count());
        $this->assertSame('nflx-eu-25', MarketplaceProductOverride::forMarketplace('g2g')->sole()->g2g_product_id);
        $this->assertSame('Netflix 25 EUR', MarketplaceProductOverride::forMarketplace('g2a')->sole()->search_term);
    }

    /** Re-saving the same marketplace updates rather than duplicating. */
    public function test_saving_twice_for_one_marketplace_updates_in_place(): void
    {
        $product = $this->product();

        $this->save(['product_id' => $product->id, 'g2g_product_id' => 'first'])->assertOk();
        $this->save(['product_id' => $product->id, 'g2g_product_id' => 'second'])->assertOk();

        $this->assertSame(1, MarketplaceProductOverride::count());
        $this->assertSame('second', MarketplaceProductOverride::sole()->g2g_product_id);
    }

    /** Removing a G2G mapping must not take the G2A one with it. */
    public function test_removing_a_mapping_only_affects_its_own_marketplace(): void
    {
        $product = $this->product();

        $this->save(['marketplace' => 'g2g', 'product_id' => $product->id, 'g2g_product_id' => 'a'])->assertOk();
        $this->save(['marketplace' => 'g2a', 'product_id' => $product->id, 'search_term' => 'b'])->assertOk();

        $this->actingAs($this->admin())
            ->postJson(route('admin.match.reviews.override.destroy'), [
                'marketplace' => 'g2g',
                'product_id'  => $product->id,
            ])->assertOk();

        $this->assertSame(0, MarketplaceProductOverride::forMarketplace('g2g')->count());
        $this->assertSame(1, MarketplaceProductOverride::forMarketplace('g2a')->count());
    }

    /** The review queue is per marketplace too. */
    public function test_resolving_a_review_only_resolves_it_for_that_marketplace(): void
    {
        $product = $this->product();

        foreach (['g2g', 'g2a'] as $marketplace) {
            MarketplaceMatchReview::create([
                'marketplace'  => $marketplace,
                'product_id'   => $product->id,
                'product_name' => $product->name,
                'status'       => MarketplaceMatchReview::STATUS_PENDING,
            ]);
        }

        $this->save(['marketplace' => 'g2g', 'product_id' => $product->id, 'g2g_product_id' => 'x'])->assertOk();

        $this->assertSame(
            MarketplaceMatchReview::STATUS_RESOLVED,
            MarketplaceMatchReview::forMarketplace('g2g')->sole()->status
        );
        $this->assertSame(
            MarketplaceMatchReview::STATUS_PENDING,
            MarketplaceMatchReview::forMarketplace('g2a')->sole()->status,
            'Mapping on one marketplace says nothing about the other'
        );
    }

    // ------------------------------------------------- publishing on save

    /** Resolving a G2A match review (saving its override) must publish it, the same as G2G already does. */
    public function test_saving_a_g2a_mapping_dispatches_its_sync_job(): void
    {
        Queue::fake();

        $product = $this->product();

        $this->save(['marketplace' => 'g2a', 'product_id' => $product->id, 'search_term' => 'Netflix 25 EUR'])
            ->assertOk();

        Queue::assertPushed(SyncProductToG2AJob::class);
    }

    /** Saving a G2A mapping must never also dispatch G2G's own job. */
    public function test_saving_a_g2a_mapping_does_not_dispatch_g2g(): void
    {
        Queue::fake();

        $product = $this->product();

        $this->save(['marketplace' => 'g2a', 'product_id' => $product->id, 'search_term' => 'Netflix 25 EUR'])
            ->assertOk();

        Queue::assertNotPushed(SyncProductToG2GJob::class);
    }

    /** A rapid double-save for the same product/marketplace still only queues one sync. */
    public function test_saving_a_g2a_mapping_twice_in_quick_succession_only_queues_one_sync(): void
    {
        Queue::fake();

        $product = $this->product();
        $payload = ['marketplace' => 'g2a', 'product_id' => $product->id, 'search_term' => 'Netflix 25 EUR'];

        $this->save($payload)->assertOk();
        $this->save($payload)->assertOk();

        Queue::assertPushed(SyncProductToG2AJob::class, 1);
    }

    /** A viewer must not be able to change a mapping. */
    public function test_a_viewer_cannot_save_a_mapping(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->postJson(route('admin.match.reviews.override.store'), [
                'product_id'     => $this->product()->id,
                'g2g_product_id' => 'x',
            ])->assertForbidden();

        $this->assertSame(0, MarketplaceProductOverride::count());
    }
}
