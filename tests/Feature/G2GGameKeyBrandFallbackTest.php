<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GProductMatcher;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A Game Key's brand_slug is its publisher ("rockstar games", "the fun pimps
 * entertainment llc" -- see SyncSupplierCatalogJob's own comment on why a
 * game's brand is deliberately its publisher, not its title). G2G has no
 * "publisher" concept for these listings: it caches the game's own title as
 * the brand instead ("No Man's Sky", "7 Days to Die"), confirmed directly
 * against g2g_brands in this session's investigation. A publisher-scoped
 * lookup in tryCategoryCandidate() therefore almost never finds anything for
 * a Game Key, and finds nothing at all when brand_slug is blank (common for
 * suppliers that never state one).
 *
 * The fix: when store_category is GAME_KEYS and the publisher lookup finds
 * nothing, fall back to the same normalised title Product::identityFor()
 * already computes for a Game Key's own unified_key (Product::normaliseTitle(),
 * reused as-is), and search G2GBrand.brand_name with it the exact same way.
 * This only changes which brand_id narrows the product search -- it never
 * selects a product or attribute by itself. G2GProductMatcher's own
 * confidence rules, and the existing Match Review fallback, are untouched.
 */
class G2GGameKeyBrandFallbackTest extends TestCase
{
    use RefreshDatabase;

    private function gameKeyProduct(array $o = []): Product
    {
        $product = Product::create([
            'slug'           => $o['slug'] ?? 'no-mans-sky-steam-key-global',
            'name'           => $o['name'] ?? 'No Man\'s Sky Steam Key GLOBAL',
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => array_key_exists('brand_slug', $o) ? $o['brand_slug'] : 'hello games',
            'platform'       => $o['platform'] ?? 'Steam',
            'region_code'    => $o['region'] ?? 'GLOBAL',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'keybin',
            'supplier_sku'    => $o['sku'] ?? 'sku-nms-1',
            'cost_price'      => 20.00,
            'currency'        => 'USD',
            'stock_available' => true,
            'stock_quantity'  => 10,
            'is_paused'       => false,
        ]);

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
            'status'      => MarketplaceListing::STATUS_LISTED,
        ]);

        return $product;
    }

    private function seedCategory(string $serviceId, string $categoryId = 'cat-game-keys'): void
    {
        G2GCategory::create([
            'category_id'   => $categoryId,
            'service_id'    => $serviceId,
            'category_name' => 'Gift Cards',
        ]);
    }

    private function confidentMatcherResult(string $productId): array
    {
        return [
            'product'   => ['product_id' => $productId, 'product_name' => 'No Man\'s Sky'],
            'score'     => 1.0,
            'confident' => true,
            'reason'    => 'test fixture: confident match',
            'runner_up' => null,
            'parsed'    => [],
        ];
    }

    /** The core case: publisher brand_slug matches nothing, the title does. */
    public function test_a_game_key_falls_back_to_its_title_when_the_publisher_brand_matches_nothing(): void
    {
        $this->seedCategory('games-service');

        // No "hello games" brand exists anywhere -- only the title itself,
        // exactly as g2g_brands actually holds these in the real catalogue.
        G2GBrand::create([
            'service_id' => 'games-service',
            'brand_id'   => 'brand-no-mans-sky',
            'brand_name' => "No Man's Sky",
        ]);

        $product = $this->gameKeyProduct(['brand_slug' => 'hello games']);
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('games-service', 'brand-no-mans-sky', '', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-no-mans-sky', 'product_name' => 'No Man\'s Sky'],
                ]]]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('g2g-no-mans-sky', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-nms']]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')->once()->andReturn($this->confidentMatcherResult('g2g-no-mans-sky'));
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('g2g-no-mans-sky', $mapping->g2g_product_id);
    }

    /** An existing publisher-brand match must keep working exactly as before -- the fallback must never override it. */
    public function test_an_existing_publisher_brand_match_still_wins_over_the_title_fallback(): void
    {
        $this->seedCategory('games-service');

        // Both a publisher brand AND a title brand exist. The publisher match
        // must be used; the title brand must never even be queried.
        G2GBrand::create([
            'service_id' => 'games-service',
            'brand_id'   => 'brand-hello-games-publisher',
            'brand_name' => 'Hello Games',
        ]);

        G2GBrand::create([
            'service_id' => 'games-service',
            'brand_id'   => 'brand-no-mans-sky-title',
            'brand_name' => "No Man's Sky",
        ]);

        $product = $this->gameKeyProduct(['brand_slug' => 'hello games']);
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')->with(\Mockery::any(), 'brand-no-mans-sky-title', \Mockery::any(), \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with('games-service', 'brand-hello-games-publisher', '', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-no-mans-sky', 'product_name' => 'No Man\'s Sky'],
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-nms']]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')->once()->andReturn($this->confidentMatcherResult('g2g-no-mans-sky'));
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
    }

    /** A blank brand_slug (common for suppliers that never state a publisher) must still reach the title fallback. */
    public function test_a_game_key_with_a_blank_brand_slug_still_uses_its_title(): void
    {
        $this->seedCategory('games-service');

        // The real g2g_brands catalogue carries this game under its plain
        // title too, separately from the platform-suffixed variants -- this
        // is the entry the fallback is expected to find.
        G2GBrand::create([
            'service_id' => 'games-service',
            'brand_id'   => 'brand-crew-2',
            'brand_name' => 'The Crew 2',
        ]);

        $product = $this->gameKeyProduct([
            'brand_slug' => '',
            'name'       => 'The Crew 2 - Ubisoft Connect - EUROPE',
            'platform'   => 'UbisoftConnect',
            'region'     => 'EU',
            'sku'        => 'sku-crew-2',
        ]);
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('games-service', 'brand-crew-2', '', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-crew-2', 'product_name' => 'The Crew 2'],
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-crew-2']]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')->once()->andReturn([
                'product'   => ['product_id' => 'g2g-crew-2', 'product_name' => 'The Crew 2'],
                'score'     => 1.0,
                'confident' => true,
                'reason'    => 'test fixture: confident match',
                'runner_up' => null,
                'parsed'    => [],
            ]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
    }

    /**
     * A title match narrows the search, but never forces a result: when
     * G2GProductMatcher itself isn't confident, this must still go to Match
     * Review exactly like any other unconfident match -- never an arbitrary
     * pick just because a brand_id was found.
     */
    public function test_an_unconfident_title_match_still_goes_to_match_review(): void
    {
        $this->seedCategory('games-service');

        G2GBrand::create([
            'service_id' => 'games-service',
            'brand_id'   => 'brand-no-mans-sky',
            'brand_name' => "No Man's Sky",
        ]);

        $product = $this->gameKeyProduct(['brand_slug' => 'hello games']);
        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('games-service', 'brand-no-mans-sky', '', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-ambiguous', 'product_name' => 'Something Else Entirely'],
                ]]]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')->once()->andReturn([
                'product'   => null,
                'score'     => 0.0,
                'confident' => false,
                'reason'    => 'test fixture: no confident match',
                'runner_up' => null,
                'parsed'    => [],
            ]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => \App\Models\MarketplaceMatchReview::STATUS_PENDING,
        ]);

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertNotSame('synced', $mapping->status);
    }

    /**
     * Gift cards/top-ups/accounts must be completely unaffected: the fallback
     * is gated on store_category === GAME_KEYS, so a gift card with a brand
     * that doesn't match anything must fall through to the pre-existing
     * category-alone tier exactly as before -- never try its own name as a
     * brand.
     */
    public function test_a_gift_card_never_uses_the_title_fallback(): void
    {
        $this->seedCategory('gift-cards-service', 'cat-gift-cards');

        // A brand happens to exist whose name matches the gift card's own
        // *name* -- if the fallback ever ran for gift cards, this would be
        // found and change the request. It must not be reached at all.
        G2GBrand::create([
            'service_id' => 'gift-cards-service',
            'brand_id'   => 'brand-should-never-be-used',
            'brand_name' => 'Adidas Gift Card',
        ]);

        $product = Product::create([
            'slug'           => 'adidas-gift-card-unmatched-brand',
            'name'           => 'Adidas Gift Card',
            'category'       => 'Gift Card',
            'store_category' => 'gift_cards',
            'brand_slug'     => 'not-a-real-g2g-brand',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-adidas',
            'cost_price'      => 5.00,
            'currency'        => 'USD',
            'stock_available' => true,
            'stock_quantity'  => 10,
            'is_paused'       => false,
        ]);

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
            'status'      => MarketplaceListing::STATUS_LISTED,
        ]);

        G2GProductMapping::create(['product_id' => $product->id]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')->with(\Mockery::any(), 'brand-should-never-be-used', \Mockery::any(), \Mockery::any());

            // Falls straight to the category-alone tier, exactly as before this
            // change. A non-empty (but non-matching) result, same as the sibling
            // G2GBrandServiceScopingTest fixture, so resolveBrandAndCategory()'s
            // own candidate list is reused by lookupG2GProductId() rather than
            // re-searched -- a pre-existing behaviour of the category-alone tier
            // when it comes back empty, unrelated to this change.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'cat-gift-cards', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'g2g-unrelated', 'product_name' => 'Unrelated Product'],
                ]]]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')->once()->andReturn([
                'product'   => null,
                'score'     => 0.0,
                'confident' => false,
                'reason'    => 'test fixture: no confident match',
                'runner_up' => null,
                'parsed'    => [],
            ]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => \App\Models\MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }
}
