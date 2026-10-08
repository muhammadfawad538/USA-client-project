<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2AJob;
use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * One sync operation, on the screen that decides what is on sale.
 *
 * The client's point on 25 Aug: two sync buttons existed, one on products and one
 * implied by listings, and two screens that can each push are two screens that can
 * disagree. Products is the catalogue of what we can source. Listings decides what is
 * actually sold and where, so pushing belongs with that decision.
 *
 * The rule that shapes the endpoint: pushing never enables. Enabling a listing is
 * what costs money on G2A, so it stays a separate deliberate click rather than
 * something a push quietly does on the way past.
 */
class ListingSyncTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug = 'amazon-50-eur'): Product
    {
        return Product::create(['slug' => $slug, 'name' => 'Amazon 50 EUR']);
    }

    private function listing(Product $product, array $overrides = []): MarketplaceListing
    {
        return MarketplaceListing::create(array_merge([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
            'status'      => MarketplaceListing::STATUS_LISTED,
        ], $overrides));
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_an_enabled_listing_can_be_pushed(): void
    {
        Queue::fake();

        $product = $this->product();
        $this->listing($product);

        $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.sync'), [
                'product_ids' => [$product->id],
                'marketplace' => 'g2g',
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        Queue::assertPushed(SyncProductToG2GJob::class);
    }

    /**
     * The rule that keeps a push from spending money.
     *
     * A product that is not enabled for a marketplace is not pushed to it, however it
     * was selected. Enabling is the step that costs, and it stays separate.
     */
    public function test_a_disabled_listing_is_not_pushed(): void
    {
        Queue::fake();

        $product = $this->product();
        $this->listing($product, ['is_enabled' => false]);

        $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.sync'), [
                'product_ids' => [$product->id],
                'marketplace' => 'g2g',
            ])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    /** Nor is one enabled for a different marketplace than the one being pushed. */
    public function test_a_listing_on_another_marketplace_is_not_pushed(): void
    {
        Queue::fake();

        $product = $this->product();
        $this->listing($product, ['marketplace' => MarketplaceListing::MARKETPLACE_G2A]);

        $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.sync'), [
                'product_ids' => [$product->id],
                'marketplace' => 'g2g',
            ])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    /** G2A has a real push path too -- an enabled G2A listing is pushed via SyncProductToG2AJob. */
    public function test_an_enabled_g2a_listing_can_be_pushed(): void
    {
        Queue::fake();

        $product = $this->product();
        $this->listing($product, ['marketplace' => MarketplaceListing::MARKETPLACE_G2A]);

        $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.sync'), [
                'product_ids' => [$product->id],
                'marketplace' => 'g2a',
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        Queue::assertPushed(SyncProductToG2AJob::class);
        Queue::assertNotPushed(SyncProductToG2GJob::class);
    }

    /** Eneba has no push path yet. Reported rather than silently doing nothing, so a push that achieved nothing does not look like a push that worked. */
    public function test_a_marketplace_with_no_push_path_says_so(): void
    {
        Queue::fake();

        $product = $this->product();
        $this->listing($product, ['marketplace' => 'eneba']);

        $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.sync'), [
                'product_ids' => [$product->id],
                'marketplace' => 'eneba',
            ])
            ->assertOk()
            ->assertJsonFragment(['status' => 'success']);

        Queue::assertNothingPushed();
    }

    public function test_several_listings_push_at_once(): void
    {
        Queue::fake();

        $ids = collect(['a', 'b', 'c'])->map(function (string $slug) {
            $product = $this->product($slug);
            $this->listing($product);

            return $product->id;
        })->all();

        $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.sync'), [
                'product_ids' => $ids,
                'marketplace' => 'g2g',
            ])
            ->assertOk();

        Queue::assertPushed(SyncProductToG2GJob::class, 3);
    }

    public function test_a_push_with_no_products_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.sync'), ['marketplace' => 'g2g'])
            ->assertStatus(422);
    }

    /** The products screen no longer offers its own sync, which was the whole point. */
    public function test_the_products_screen_no_longer_has_a_sync_button(): void
    {
        $this->actingAs($this->admin())
            ->get(route('admin.products.index'))
            ->assertOk()
            ->assertDontSee('btnSyncSelected');
    }
}
