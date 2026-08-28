<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Switching many products on at once.
 *
 * Requested by the client on 20 Aug: enabling twenty thousand products one at a
 * time is not a workflow. It sits against his own earlier constraint, that G2A
 * charges a fee for every offer created, so the tension is deliberate — the action
 * exists, but only over products someone has named, never over everything.
 */
class BulkListingToggleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** @return array<int, int> */
    private function products(int $count): array
    {
        $ids = [];

        // Slugs are unique in the database, so they must be unique across every
        // call within a test, not just within one call.
        for ($i = 0; $i < $count; $i++) {
            $n = Product::count() + 1;

            $ids[] = Product::create([
                'slug' => 'product-'.$n,
                'name' => 'Product '.$n,
            ])->id;
        }

        return $ids;
    }

    private function bulk(array $payload)
    {
        return $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.bulk'), $payload);
    }

    // ------------------------------------------------------------ the action

    public function test_several_products_can_be_enabled_in_one_action(): void
    {
        $ids = $this->products(5);

        $this->bulk(['product_ids' => $ids, 'marketplace' => 'g2g', 'enabled' => true])
            ->assertOk()
            ->assertJsonPath('changed', 5);

        $this->assertSame(5, MarketplaceListing::forMarketplace('g2g')->enabled()->count());
    }

    public function test_several_products_can_be_disabled_in_one_action(): void
    {
        $ids = $this->products(3);
        $this->bulk(['product_ids' => $ids, 'marketplace' => 'g2g', 'enabled' => true]);

        $this->bulk(['product_ids' => $ids, 'marketplace' => 'g2g', 'enabled' => false])
            ->assertOk()
            ->assertJsonPath('changed', 3);

        $this->assertSame(0, MarketplaceListing::forMarketplace('g2g')->enabled()->count());
    }

    /** Enabling one marketplace must still say nothing about the other. */
    public function test_a_bulk_action_touches_only_the_named_marketplace(): void
    {
        $ids = $this->products(4);

        $this->bulk(['product_ids' => $ids, 'marketplace' => 'g2g', 'enabled' => true])->assertOk();

        $this->assertSame(4, MarketplaceListing::forMarketplace('g2g')->enabled()->count());
        $this->assertSame(0, MarketplaceListing::forMarketplace('g2a')->enabled()->count());
    }

    // ------------------------------------------------------- the cost guard

    /**
     * The figure the client is deciding on is what this run will cost, so products
     * already enabled must not be counted as newly listed.
     */
    public function test_products_already_enabled_are_not_counted_as_changed(): void
    {
        $ids = $this->products(5);
        $this->bulk(['product_ids' => array_slice($ids, 0, 3), 'marketplace' => 'g2g', 'enabled' => true]);

        $this->bulk(['product_ids' => $ids, 'marketplace' => 'g2g', 'enabled' => true])
            ->assertOk()
            ->assertJsonPath('changed', 2)
            ->assertJsonPath('unchanged', 3);
    }

    /** G2A costs money per offer, so switching on there says so. */
    public function test_enabling_on_g2a_warns_about_the_per_offer_fee(): void
    {
        $this->bulk(['product_ids' => $this->products(2), 'marketplace' => 'g2a', 'enabled' => true])
            ->assertOk()
            ->assertJsonFragment(['status' => true]);

        $message = $this->bulk(['product_ids' => $this->products(2), 'marketplace' => 'g2a', 'enabled' => true])
            ->json('message');

        $this->assertStringContainsString('fee per offer', $message);
    }

    /** Switching off costs nothing, so it must not warn about a fee. */
    public function test_disabling_does_not_warn_about_a_fee(): void
    {
        $ids = $this->products(2);
        $this->bulk(['product_ids' => $ids, 'marketplace' => 'g2a', 'enabled' => true]);

        $message = $this->bulk(['product_ids' => $ids, 'marketplace' => 'g2a', 'enabled' => false])->json('message');

        $this->assertStringNotContainsString('fee', $message);
    }

    /**
     * The constraint that survives the feature. There is no way to say "everything"
     * — the caller must name the products, and only so many at a time.
     */
    public function test_a_run_larger_than_the_cap_is_refused(): void
    {
        $this->bulk([
            'product_ids' => range(1, 501),
            'marketplace' => 'g2g',
            'enabled'     => true,
        ])->assertStatus(422);
    }

    public function test_a_bulk_action_with_no_products_is_refused(): void
    {
        $this->bulk(['product_ids' => [], 'marketplace' => 'g2g', 'enabled' => true])
            ->assertStatus(422);
    }

    public function test_an_unknown_marketplace_is_refused(): void
    {
        $this->bulk(['product_ids' => $this->products(1), 'marketplace' => 'nowhere', 'enabled' => true])
            ->assertStatus(422);
    }

    /** Nothing is listed by default, bulk action or not. */
    public function test_nothing_is_enabled_without_being_asked_for(): void
    {
        $this->products(10);

        $this->assertSame(0, MarketplaceListing::enabled()->count());
    }

    /** A reviewer must not be able to spend money by listing in bulk. */
    public function test_a_viewer_cannot_bulk_enable(): void
    {
        $ids = $this->products(3);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->postJson(route('admin.marketplace.listings.bulk'), [
                'product_ids' => $ids,
                'marketplace' => 'g2a',
                'enabled'     => true,
            ])->assertForbidden();

        $this->assertSame(0, MarketplaceListing::enabled()->count());
    }
}
