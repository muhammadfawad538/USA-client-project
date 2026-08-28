<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * G2G and G2A list independently — the client's requirement of 6 Aug.
 *
 * The money reason: G2A charges a fee for every offer created, by API or by hand,
 * and takes a higher commission. Pushing the catalogue there without meaning to
 * costs real money before a single sale, so enabling one marketplace must say
 * nothing whatsoever about the other.
 */
class MarketplaceListingControlTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $slug = 'test-product'): Product
    {
        return Product::create(['slug' => $slug, 'name' => 'Test Product']);
    }

    /** The default position: a new product is on sale nowhere. */
    public function test_a_product_is_not_listed_anywhere_by_default(): void
    {
        $product = $this->product();

        $this->assertFalse(MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2G));
        $this->assertFalse(MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2A));
    }

    /** A record that exists but is not enabled still means no. */
    public function test_an_unenabled_record_does_not_permit_listing(): void
    {
        $product = $this->product();

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => false,
        ]);

        $this->assertFalse(MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2G));
    }

    /**
     * The central guarantee: turning on G2G must not turn on G2A.
     */
    public function test_enabling_one_marketplace_does_not_enable_the_other(): void
    {
        $product = $this->product();

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
        ]);

        $this->assertTrue(MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2G));
        $this->assertFalse(
            MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2A),
            'G2A charges per offer; it must never be enabled as a side effect'
        );
    }

    public function test_the_reverse_also_holds(): void
    {
        $product = $this->product();

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2A,
            'is_enabled'  => true,
        ]);

        $this->assertTrue(MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2A));
        $this->assertFalse(MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2G));
    }

    /** A paused listing stops being pushed without losing its history. */
    public function test_a_paused_listing_is_not_pushed(): void
    {
        $product = $this->product();

        $listing = MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
            'external_offer_id' => 'offer-123',
        ]);

        $this->assertTrue(MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2G));

        $listing->update(['status' => MarketplaceListing::STATUS_PAUSED]);

        $this->assertFalse(MarketplaceListing::allows($product->id, MarketplaceListing::MARKETPLACE_G2G));
        $this->assertSame('offer-123', $listing->fresh()->external_offer_id, 'History is kept');
    }

    /** One state per product per marketplace, enforced by the database. */
    public function test_a_product_cannot_have_two_states_on_one_marketplace(): void
    {
        $product = $this->product();

        $row = ['product_id' => $product->id, 'marketplace' => MarketplaceListing::MARKETPLACE_G2G];
        MarketplaceListing::create($row);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        MarketplaceListing::create($row);
    }

    /** Each marketplace tracks its own price, since they price independently. */
    public function test_each_marketplace_keeps_its_own_listed_price(): void
    {
        $product = $this->product();

        MarketplaceListing::create([
            'product_id' => $product->id, 'marketplace' => 'g2g',
            'is_enabled' => true, 'listed_price' => 10.00, 'listed_currency' => 'USD',
        ]);
        MarketplaceListing::create([
            'product_id' => $product->id, 'marketplace' => 'g2a',
            'is_enabled' => true, 'listed_price' => 11.50, 'listed_currency' => 'USD',
        ]);

        $prices = MarketplaceListing::where('product_id', $product->id)
            ->pluck('listed_price', 'marketplace');

        $this->assertSame(10.00, $prices['g2g']);
        $this->assertSame(11.50, $prices['g2a'], 'G2A prices higher to absorb its commission');
    }

    /** Bulk-enabling one marketplace must leave the other untouched. */
    public function test_bulk_enabling_g2g_leaves_g2a_alone(): void
    {
        $products = collect(range(1, 5))->map(fn ($i) => $this->product("product-{$i}"));

        foreach ($products as $p) {
            MarketplaceListing::create(['product_id' => $p->id, 'marketplace' => 'g2g', 'is_enabled' => true]);
        }

        $this->assertSame(5, MarketplaceListing::forMarketplace('g2g')->enabled()->count());
        $this->assertSame(0, MarketplaceListing::forMarketplace('g2a')->enabled()->count());
    }
}
