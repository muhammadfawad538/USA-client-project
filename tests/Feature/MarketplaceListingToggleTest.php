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
 * Enabling a single product for a marketplace (the per-product toggle, not
 * the bulk action -- see BulkListingToggleTest for that one).
 *
 * G2A has no admin "sync" button the way G2G's product list does, and its own
 * scheduled drift refresh could be hours away, so enabling G2A here is what
 * has to publish the first offer. G2G is deliberately left exactly as it was:
 * its own existing sync buttons already cover publishing, so this toggle
 * endpoint must not start dispatching for it too.
 */
class MarketplaceListingToggleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function product(string $slug = 'test-product'): Product
    {
        return Product::create(['slug' => $slug, 'name' => 'Test Product']);
    }

    private function toggle(array $payload)
    {
        return $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.toggle'), $payload);
    }

    public function test_enabling_g2a_dispatches_sync_product_to_g2a_job(): void
    {
        Queue::fake();

        $product = $this->product();

        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2a', 'enabled' => true])
            ->assertOk();

        Queue::assertPushed(SyncProductToG2AJob::class);
    }

    public function test_disabling_g2a_does_not_dispatch_a_sync(): void
    {
        Queue::fake();

        $product = $this->product();
        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2a', 'enabled' => true]);
        Queue::fake(); // reset the count from the enable above

        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2a', 'enabled' => false])
            ->assertOk();

        Queue::assertNotPushed(SyncProductToG2AJob::class);
    }

    /** G2G keeps its existing behaviour: its own admin sync buttons publish it, not this toggle. */
    public function test_enabling_g2g_does_not_dispatch_anything_from_this_endpoint(): void
    {
        Queue::fake();

        $product = $this->product();

        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2g', 'enabled' => true])
            ->assertOk();

        Queue::assertNotPushed(SyncProductToG2GJob::class);
        Queue::assertNotPushed(SyncProductToG2AJob::class);
    }

    public function test_the_enable_message_reflects_the_immediate_g2a_dispatch(): void
    {
        $product = $this->product();

        $message = $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2a', 'enabled' => true])
            ->json('message');

        $this->assertStringContainsString('queued for G2A sync', $message);
    }

    public function test_the_g2g_enable_message_is_unchanged(): void
    {
        $product = $this->product();

        $message = $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2g', 'enabled' => true])
            ->json('message');

        $this->assertStringContainsString('will be listed on G2G at the next sync', $message);
    }

    public function test_the_listing_row_is_still_created_and_enabled(): void
    {
        $product = $this->product();

        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2a', 'enabled' => true])->assertOk();

        $this->assertTrue(
            MarketplaceListing::where('product_id', $product->id)
                ->forMarketplace('g2a')
                ->enabled()
                ->exists()
        );
    }
}
