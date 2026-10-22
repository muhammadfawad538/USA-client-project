<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GCategory;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The confirmed live #7164 ("King of Seas (Xbox One) - Xbox Live Key -
 * EUROPE") shape: the brand-scoped search finds exactly one candidate
 * ("King of Seas PC - Steam", the only brand cached locally), which can
 * never confidently match an Xbox product -- but searchOneCategory()'s
 * category-wide tier used to never even run, because its own gate was
 * "brand-scoped list is empty", and it wasn't.
 *
 * searchOneCategory() now also widens to the category-wide tier when the
 * brand-scoped list is non-empty but none of its candidates match the
 * product's own Game-Key platform (gameKeyCandidatesHavePlatformMatch()),
 * giving a platform-correct sibling brand/product -- one that brand
 * enumeration's own 1,000-brand-per-service cap may never have
 * surfaced -- a chance to be found. G2GProductMatcher::match() still makes
 * every actual accept/reject decision, completely unchanged.
 */
class GameKeyCategoryWidePlatformFallbackTest extends TestCase
{
    use RefreshDatabase;

    private function gameKeyProduct(string $name, string $platform): Product
    {
        $product = Product::create([
            'slug'           => str($name)->slug()->value().'-'.uniqid(),
            'name'           => $name,
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => null,
            'platform'       => $platform,
            'region_code'    => 'GLOBAL',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'keybin',
            'supplier_sku'    => 'sku-'.$product->id,
            'cost_price'      => 15.00,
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

    private function nonGameKeyProduct(string $name, string $brandSlug): Product
    {
        $product = Product::create([
            'slug'           => str($name)->slug()->value().'-'.uniqid(),
            'name'           => $name,
            'category'       => 'Gift Card',
            'store_category' => 'gift_cards',
            'brand_slug'     => $brandSlug,
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-'.$product->id,
            'cost_price'      => 10.00,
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

    private function category(): G2GCategory
    {
        return G2GCategory::create([
            'category_id'   => 'retail-'.uniqid(),
            'service_id'    => 'svc-giftcards',
            'category_name' => 'Retail Gift Cards',
        ]);
    }

    /** @param array<int, array<string, string>> $candidates */
    private function searchResponse(array $candidates): array
    {
        return ['payload' => ['product_list' => $candidates]];
    }

    private function tryCandidate(Product $product, G2GCategory $category): array
    {
        $job = new SyncProductToG2GJob($product);

        return (new \ReflectionMethod($job, 'searchOneCategory'))
            ->invoke($job, app(G2GService::class), $product, $category, 'king-of-seas-brand');
    }

    // ----------------------------------------------------- 1) brand-scoped Steam candidate + local Xbox -> fallback allowed

    public function test_the_category_wide_fallback_runs_when_the_brand_scoped_candidate_is_the_wrong_platform(): void
    {
        $category = $this->category();

        $this->mock(G2GService::class, function ($mock) use ($category) {
            $mock->shouldReceive('products')
                ->with($category->service_id, 'king-of-seas-brand', '', \Mockery::any())
                ->once()
                ->andReturn($this->searchResponse([
                    ['product_id' => 'kos-steam', 'product_name' => 'Gift Cards > King of Seas PC - Steam > Global'],
                ]));

            $mock->shouldReceive('products')
                ->with('', '', $category->category_id, \Mockery::any())
                ->once()
                ->andReturn($this->searchResponse([]));
        });

        $product = $this->gameKeyProduct('King of Seas (Xbox One) - Xbox Live Key - EUROPE', 'Xbox');

        $this->tryCandidate($product, $category);

        // The mock's own ->once() expectations on the category-wide call
        // are the assertion -- Mockery fails the test if that call was
        // never made.
        $this->assertTrue(true);
    }

    // ----------------------------------------------------- 2) fallback finds an Xbox candidate -> it is the one scored confidently

    public function test_a_platform_compatible_candidate_found_by_the_fallback_is_selected(): void
    {
        $category = $this->category();

        $this->mock(G2GService::class, function ($mock) use ($category) {
            $mock->shouldReceive('products')
                ->with($category->service_id, 'king-of-seas-brand', '', \Mockery::any())
                ->andReturn($this->searchResponse([
                    ['product_id' => 'kos-steam', 'product_name' => 'Gift Cards > King of Seas PC - Steam > Global'],
                ]));

            $mock->shouldReceive('products')
                ->with('', '', $category->category_id, \Mockery::any())
                ->andReturn($this->searchResponse([
                    ['product_id' => 'kos-xbox', 'product_name' => 'Gift Cards > King of Seas Xbox > Global'],
                ]));
        });

        $product = $this->gameKeyProduct('King of Seas (Xbox One) - Xbox Live Key - EUROPE', 'Xbox');

        $candidates = $this->tryCandidate($product, $category);

        $productIds = array_column($candidates, 'product_id');
        $this->assertContains('kos-xbox', $productIds);

        $matchResult = app(\App\Services\G2GProductMatcher::class)->match($product, $candidates);
        $this->assertTrue($matchResult['confident']);
        $this->assertSame('kos-xbox', $matchResult['product']['product_id']);
    }

    // ----------------------------------------------------- 3) fallback finds only another Steam candidate -> still Manual Review

    public function test_still_ends_in_manual_review_when_the_fallback_finds_no_platform_compatible_candidate(): void
    {
        $category = $this->category();

        $this->mock(G2GService::class, function ($mock) use ($category) {
            $mock->shouldReceive('products')
                ->with($category->service_id, 'king-of-seas-brand', '', \Mockery::any())
                ->andReturn($this->searchResponse([
                    ['product_id' => 'kos-steam', 'product_name' => 'Gift Cards > King of Seas PC - Steam > Global'],
                ]));

            $mock->shouldReceive('products')
                ->with('', '', $category->category_id, \Mockery::any())
                ->andReturn($this->searchResponse([
                    ['product_id' => 'unrelated', 'product_name' => 'Gift Cards > Totally Unrelated Brand PC - Steam > Global'],
                ]));
        });

        $product = $this->gameKeyProduct('King of Seas (Xbox One) - Xbox Live Key - EUROPE', 'Xbox');

        $candidates = $this->tryCandidate($product, $category);

        $matchResult = app(\App\Services\G2GProductMatcher::class)->match($product, $candidates);
        $this->assertFalse($matchResult['confident']);
    }

    // ----------------------------------------------------- 4) brand-scoped Steam candidate + local Steam -> unchanged, no widening

    public function test_the_category_wide_fallback_does_not_run_when_the_brand_scoped_candidate_already_matches_platform(): void
    {
        $category = $this->category();

        $this->mock(G2GService::class, function ($mock) use ($category) {
            $mock->shouldReceive('products')
                ->with($category->service_id, 'king-of-seas-brand', '', \Mockery::any())
                ->once()
                ->andReturn($this->searchResponse([
                    ['product_id' => 'kos-steam', 'product_name' => 'Gift Cards > King of Seas PC - Steam > Global'],
                ]));

            $mock->shouldReceive('products')
                ->with('', '', $category->category_id, \Mockery::any())
                ->never();
        });

        $product = $this->gameKeyProduct('King of Seas Steam Key GLOBAL', 'Steam');

        $candidates = $this->tryCandidate($product, $category);

        $this->assertCount(1, $candidates);
        $this->assertSame('kos-steam', $candidates[0]['product_id']);
    }

    // ----------------------------------------------------- 5) non-Game-Key product -> unchanged, no widening

    public function test_the_category_wide_fallback_does_not_run_for_a_non_game_key_product(): void
    {
        $category = $this->category();

        $this->mock(G2GService::class, function ($mock) use ($category) {
            $mock->shouldReceive('products')
                ->with($category->service_id, 'king-of-seas-brand', '', \Mockery::any())
                ->once()
                ->andReturn($this->searchResponse([
                    ['product_id' => 'kos-steam', 'product_name' => 'Gift Cards > King of Seas PC - Steam > Global'],
                ]));

            $mock->shouldReceive('products')
                ->with('', '', $category->category_id, \Mockery::any())
                ->never();
        });

        $product = $this->nonGameKeyProduct('King of Seas Gift Card', 'king of seas');

        $candidates = $this->tryCandidate($product, $category);

        $this->assertCount(1, $candidates);
        $this->assertSame('kos-steam', $candidates[0]['product_id']);
    }

    // ----------------------------------------------------- 6) the same product returned by both tiers is not double-counted

    public function test_the_same_candidate_returned_by_both_tiers_is_not_treated_as_a_duplicate_tie(): void
    {
        $category = $this->category();

        $this->mock(G2GService::class, function ($mock) use ($category) {
            $mock->shouldReceive('products')
                ->with($category->service_id, 'king-of-seas-brand', '', \Mockery::any())
                ->andReturn($this->searchResponse([
                    ['product_id' => 'kos-steam', 'product_name' => 'Gift Cards > King of Seas PC - Steam > Global'],
                ]));

            // The category-wide tier re-returns the SAME product -- a real
            // possibility once it searches the whole category rather than
            // just this one brand.
            $mock->shouldReceive('products')
                ->with('', '', $category->category_id, \Mockery::any())
                ->andReturn($this->searchResponse([
                    ['product_id' => 'kos-steam', 'product_name' => 'Gift Cards > King of Seas PC - Steam > Global'],
                ]));
        });

        $product = $this->gameKeyProduct('King of Seas (Xbox One) - Xbox Live Key - EUROPE', 'Xbox');

        $candidates = $this->tryCandidate($product, $category);

        $this->assertCount(1, $candidates, 'the duplicate product_id must be collapsed to one entry');
    }
}
