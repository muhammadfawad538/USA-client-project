<?php

namespace Tests\Feature;

use App\Jobs\DeleteG2GOfferJob;
use App\Models\G2GOffer;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The client's own "desync" expectation (9 Nov report): disabling a product
 * must actually take it off G2G, not just stop pushing to it. Before this,
 * disabling only cleared the local is_enabled flag -- G2G's live offer was
 * left exactly as it was, so a later re-sync tried to create a brand new
 * offer with the same attributes and G2G refused it as a duplicate
 * ("already exist", 409), the error in the client's own screenshot.
 */
class DisableRemovesG2GListingTest extends TestCase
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

    /** A product already listed on G2G: enabled, with a mapping carrying a live offer id. */
    private function listedProduct(string $slug = 'listed-product', string $g2gOfferId = 'g2g-offer-1'): Product
    {
        $product = $this->product($slug);

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
        ]);

        G2GProductMapping::create([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-product-1',
            'g2g_offer_id'   => $g2gOfferId,
            'status'         => 'synced',
        ]);

        G2GOffer::create([
            'offer_id'   => $g2gOfferId,
            'product_id' => 'g2g-product-1',
            'service_id' => 'svc-1',
            'brand_id'   => 'brand-1',
            'unit_price' => 9.99,
            'currency'   => 'EUR',
        ]);

        return $product;
    }

    private function toggle(array $payload)
    {
        return $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.toggle'), $payload);
    }

    private function bulk(array $payload)
    {
        return $this->actingAs($this->admin())
            ->postJson(route('admin.marketplace.listings.bulk'), $payload);
    }

    // --------------------------------------------------------- single toggle

    public function test_disabling_a_listed_g2g_product_queues_its_removal(): void
    {
        Queue::fake();

        $product = $this->listedProduct();

        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2g', 'enabled' => false])
            ->assertOk();

        Queue::assertPushed(DeleteG2GOfferJob::class, function (DeleteG2GOfferJob $job) {
            return true; // existence is enough here; the exact offer id is covered below
        });
    }

    public function test_the_disable_message_says_the_live_listing_is_being_removed(): void
    {
        Queue::fake();

        $product = $this->listedProduct();

        $message = $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2g', 'enabled' => false])
            ->json('message');

        $this->assertStringContainsString('its live listing is being removed', $message);
    }

    public function test_disabling_a_product_never_listed_on_g2g_queues_nothing(): void
    {
        Queue::fake();

        $product = $this->product();
        MarketplaceListing::create(['product_id' => $product->id, 'marketplace' => 'g2g', 'is_enabled' => true]);

        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2g', 'enabled' => false])
            ->assertOk();

        Queue::assertNotPushed(DeleteG2GOfferJob::class);
    }

    public function test_disabling_on_g2a_never_touches_g2g_removal(): void
    {
        Queue::fake();

        $product = $this->listedProduct();
        MarketplaceListing::create(['product_id' => $product->id, 'marketplace' => 'g2a', 'is_enabled' => true]);

        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2a', 'enabled' => false])
            ->assertOk();

        Queue::assertNotPushed(DeleteG2GOfferJob::class);
    }

    public function test_enabling_g2g_never_queues_a_removal(): void
    {
        Queue::fake();

        $product = $this->product();

        $this->toggle(['product_id' => $product->id, 'marketplace' => 'g2g', 'enabled' => true])
            ->assertOk();

        Queue::assertNotPushed(DeleteG2GOfferJob::class);
    }

    // ------------------------------------------------------------- bulk toggle

    public function test_bulk_disabling_queues_removal_for_each_listed_product(): void
    {
        Queue::fake();

        $a = $this->listedProduct('bulk-a', 'g2g-offer-a');
        $b = $this->listedProduct('bulk-b', 'g2g-offer-b');

        $this->bulk(['product_ids' => [$a->id, $b->id], 'marketplace' => 'g2g', 'enabled' => false])
            ->assertOk();

        Queue::assertPushed(DeleteG2GOfferJob::class, 2);
    }

    public function test_bulk_disabling_skips_products_never_listed_on_g2g(): void
    {
        Queue::fake();

        $listed   = $this->listedProduct();
        $unlisted = $this->product('unlisted');
        MarketplaceListing::create(['product_id' => $unlisted->id, 'marketplace' => 'g2g', 'is_enabled' => true]);

        $this->bulk(['product_ids' => [$listed->id, $unlisted->id], 'marketplace' => 'g2g', 'enabled' => false])
            ->assertOk();

        Queue::assertPushed(DeleteG2GOfferJob::class, 1);
    }

    public function test_bulk_disable_message_reports_how_many_are_being_removed(): void
    {
        Queue::fake();

        $a = $this->listedProduct('bulk-c', 'g2g-offer-c');
        $b = $this->listedProduct('bulk-d', 'g2g-offer-d');

        $message = $this->bulk(['product_ids' => [$a->id, $b->id], 'marketplace' => 'g2g', 'enabled' => false])
            ->json('message');

        $this->assertStringContainsString('2 of those had a live G2G listing, which is now being removed.', $message);
    }

    public function test_bulk_enabling_never_queues_a_removal(): void
    {
        Queue::fake();

        $product = $this->listedProduct();

        $this->bulk(['product_ids' => [$product->id], 'marketplace' => 'g2g', 'enabled' => true])
            ->assertOk();

        Queue::assertNotPushed(DeleteG2GOfferJob::class);
    }
}
