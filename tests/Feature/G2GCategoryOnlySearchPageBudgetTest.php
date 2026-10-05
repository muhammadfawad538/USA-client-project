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
 * The category-alone tier (no brand filter, reached once a brand can't be
 * resolved locally) is bounded by MAX_CATEGORY_ONLY_SEARCH_PAGES -- 20 pages,
 * 2,000 items. Confirmed against this catalogue's own cached G2GProduct rows,
 * G2G lists each individual PC game title as its own distinct "brand" under
 * the Gift Cards service, making Retail Gift Cards/eGift Cards a far larger
 * flat population than the ordinary gift-card brands that budget was sized
 * for. A Game Key whose title sits past page 20 of that listing (but still
 * within G2G's own 1,000-brand-per-service cap) would be truncated before
 * ever being seen.
 *
 * SyncProductToG2GJob::categoryOnlySearchPageBudget() now returns a tripled
 * budget (60 pages) for store_category === GAME_KEYS only, threaded through
 * searchOneCategory() -> searchG2GProductsPaginated() and through the same
 * tier inside lookupG2GProductId(). Every other category keeps the original
 * 20-page budget exactly as before.
 *
 * These tests call searchOneCategory() directly (via reflection, same
 * pattern G2GCategoryDiscoveryTest already uses for categorySignalTokens()/
 * resolveG2GCategory()) with no brand resolvable, forcing straight into the
 * category-alone tier, and count the real, unmocked pagination loop's own
 * calls to G2GService::products() -- proving the budget actually used, not
 * just that the constant exists.
 */
class G2GCategoryOnlySearchPageBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name, string $storeCategory, string $category): Product
    {
        $product = Product::create([
            'slug'           => \Illuminate\Support\Str::slug($name).'-'.uniqid(),
            'name'           => $name,
            'category'       => $category,
            'store_category' => $storeCategory,
            'brand_slug'     => 'brand-with-no-local-g2g-cache-row',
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

    /** Runs the real, unmocked category-alone pagination loop and returns how many products() calls it made. */
    private function runCategoryAloneSearchAndCountCalls(Product $product): int
    {
        $category = G2GCategory::create([
            'category_id'   => 'retail',
            'service_id'    => 'svc-1',
            'category_name' => 'Retail Gift Cards',
        ]);

        $callCount = 0;

        $page = function () use (&$callCount) {
            $callCount++;

            // Every page returns one candidate with a completely unrelated
            // brand -- never a confident match -- plus an `after` cursor, so
            // the real pagination loop keeps going until it either exhausts
            // its own page budget or runs out of pages, exactly as it would
            // against a genuinely huge, mostly-irrelevant live category.
            return ['payload' => [
                'product_list' => [[
                    'product_id'   => "unrelated-{$callCount}",
                    'product_name' => "Totally Unrelated Brand {$callCount}",
                ]],
                'after' => "cursor-{$callCount}",
            ]];
        };

        $this->mock(G2GService::class, function ($mock) use ($page) {
            // The first page omits `after` entirely (searchG2GProductsPaginated's
            // own shape for page one) -- matched separately from every later
            // page, which always carries a cursor.
            $mock->shouldReceive('products')
                ->with('', '', 'retail', \Mockery::any())
                ->andReturnUsing($page);

            $mock->shouldReceive('products')
                ->with('', '', 'retail', \Mockery::any(), \Mockery::any())
                ->andReturnUsing($page);
        });

        $job = new SyncProductToG2GJob($product);

        // No brand resolvable -> searchOneCategory()'s service+brand and
        // brand+category tiers are both skipped, landing straight in the
        // category-alone tier this test is about.
        (new \ReflectionMethod($job, 'searchOneCategory'))->invoke($job, app(G2GService::class), $product, $category, null);

        return $callCount;
    }

    public function test_a_game_key_uses_the_tripled_category_only_page_budget(): void
    {
        $product = $this->product('Totally Unique Game XYZ Steam Key GLOBAL', 'game_keys', 'Game Key');

        $calls = $this->runCategoryAloneSearchAndCountCalls($product);

        $this->assertSame(60, $calls, 'a Game Key must walk the category-alone tier for 60 pages, not the generic 20');
    }

    public function test_a_generic_gift_card_still_uses_the_original_twenty_page_budget(): void
    {
        $product = $this->product('SomeBrand 50 EUR Gift Card', 'gift_cards', 'Gift Card');

        $calls = $this->runCategoryAloneSearchAndCountCalls($product);

        $this->assertSame(20, $calls, 'a non-Game-Key product must keep the original 20-page budget unchanged');
    }

    public function test_a_top_up_product_also_keeps_the_original_twenty_page_budget(): void
    {
        $product = $this->product('SomeBrand 500 Diamonds Top Up', 'top_up', 'Top Up');

        $calls = $this->runCategoryAloneSearchAndCountCalls($product);

        $this->assertSame(20, $calls, 'a Top Up product must keep the original 20-page budget unchanged');
    }

    /**
     * The budget helper itself, directly: proves the exact condition is
     * store_category === GAME_KEYS and nothing else about the product.
     */
    public function test_the_page_budget_helper_is_gated_only_on_store_category(): void
    {
        $gameKey = $this->product('Another Game Steam Key GLOBAL', 'game_keys', 'Game Key');
        $giftCard = $this->product('SomeBrand 10 EUR Gift Card', 'gift_cards', 'Gift Card');

        $job = new SyncProductToG2GJob($gameKey);
        $budget = new \ReflectionMethod($job, 'categoryOnlySearchPageBudget');

        $this->assertSame(60, $budget->invoke($job, $gameKey));
        $this->assertSame(20, $budget->invoke($job, $giftCard));
    }
}
