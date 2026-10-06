<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProduct;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceMatchReview;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Category resolution used to have exactly one guess: score every real category
 * by generic word overlap against the product's own taxonomy words, keep the
 * single highest scorer, trust it absolutely. That was right for Amazon (which
 * genuinely lives under "Retail Gift Cards") and wrong for Apple/Razer/Google
 * (only under the sibling "eGift Cards") and Free Fire/Mobile Legends/Steam
 * (under "Top Up", a branch sharing no words at all with "gaming gift card").
 *
 * resolveBrandAndCategory() now verifies candidates against live G2G data
 * instead of trusting the first guess -- a bounded sequence (brand history,
 * then lexically ranked categories and their siblings, then whatever's left)
 * checked through the same matcher that decides the final answer, stopping at
 * the first one that actually produces a confident match. These tests cover
 * that resolution generically: no brand name or category id is ever branched
 * on in the job itself, only in these fixtures.
 */
class G2GCategoryDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name, string $brandSlug, string $category, string $storeCategory): Product
    {
        $product = Product::create([
            'slug'           => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'name'           => $name,
            'category'       => $category,
            'store_category' => $storeCategory,
            'brand_slug'     => $brandSlug,
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-' . $product->id,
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

    private function mapping(Product $product): G2GProductMapping
    {
        return G2GProductMapping::create(['product_id' => $product->id]);
    }

    private function candidate(string $name, string $id, string $brandId = 'brand-x'): array
    {
        return ['product_id' => $id, 'product_name' => $name, 'brand_id' => $brandId];
    }

    /** N zero-signal "noise" categories, each its own unrelated service, so they never score against real tokens. */
    private function seedNoiseCategories(int $count, string $prefix): void
    {
        for ($i = 0; $i < $count; $i++) {
            G2GCategory::create([
                'category_id'   => "{$prefix}-noise-{$i}",
                'service_id'    => "{$prefix}-noise-svc-{$i}",
                'category_name' => "Unrelated Thing {$i}",
            ]);
        }
    }

    // ---------------------------------------------------- Amazon stays fast

    /**
     * The success path must not change: the base lexical pick still wins on the
     * very first attempt, so no history lookup, no sibling, no broader search is
     * ever needed. Exactly one products() call and one match() call -- identical
     * cost to before this change.
     */
    public function test_amazon_style_product_resolves_on_the_first_attempt_with_no_extra_calls(): void
    {
        G2GCategory::create(['category_id' => 'virtual_parent', 'service_id' => 'svc-1', 'category_name' => 'Gift Cards']);
        G2GCategory::create(['category_id' => 'egift', 'service_id' => 'svc-1', 'category_name' => 'eGift Cards', 'parent_id' => 'virtual_parent']);
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'svc-1', 'category_name' => 'Retail Gift Cards', 'parent_id' => 'virtual_parent']);

        $product = $this->product('Amazon.co.uk 10 GBP', 'amazon', 'giftcard', 'gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'retail', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Gift Cards > Amazon > UK', 'amazon-uk'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-1']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('retail', $mapping->g2g_category_id);
    }

    // ------------------------------------------------- sibling expansion (Tier 2)

    /**
     * The generic shape behind Apple/Razer/Google: the base lexical pick
     * ("Retail Gift Cards") has no candidates for this brand at all, but its
     * sibling ("eGift Cards") does. Resolution must fall through to it without
     * any brand name appearing in the job's own code -- only in this fixture.
     */
    public function test_a_brand_absent_from_the_base_pick_is_found_under_its_sibling_category(): void
    {
        G2GCategory::create(['category_id' => 'virtual_parent', 'service_id' => 'svc-1', 'category_name' => 'Gift Cards']);
        G2GCategory::create(['category_id' => 'egift', 'service_id' => 'svc-1', 'category_name' => 'eGift Cards', 'parent_id' => 'virtual_parent']);
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'svc-1', 'category_name' => 'Retail Gift Cards', 'parent_id' => 'virtual_parent']);

        $product = $this->product('NewBrand 25 EUR', 'newbrand', 'giftcard', 'gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // Base pick: real candidates, none for this brand.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'retail', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
                ]]]);

            // Sibling: the real candidate.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'egift', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Gift Cards > NewBrand > Global', 'newbrand-global'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-2']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('egift', $mapping->g2g_category_id);
        $this->assertSame('newbrand-global', $mapping->g2g_product_id);
    }

    // --------------------------------------------- broad discovery (Tier 3)

    /**
     * The generic shape behind Free Fire/Mobile Legends/Steam: the real category
     * ("Top Up") shares no words at all with the product's own tokens, so it
     * scores zero and would never be reached by name-similarity alone. It is
     * still found, because its service has prior G2G activity (a generic,
     * brand-blind signal used to rank zero-score candidates), ahead of a pile of
     * equally zero-scoring, history-less noise categories.
     */
    public function test_a_zero_lexical_score_category_is_found_via_broad_discovery(): void
    {
        // The real target: "Top Up", zero word overlap with "top up game credit"
        // tokens by design (no stemming), but its service has history.
        G2GCategory::create(['category_id' => 'topup', 'service_id' => 'games-svc', 'category_name' => 'Top Up']);
        G2GProduct::create(['product_id' => 'seed-1', 'service_id' => 'games-svc', 'brand_id' => 'brand-seed-1', 'product_name' => 'Top Up > SomeOtherBrand > Global']);

        // A pile of unrelated, history-less categories that also score zero.
        $this->seedNoiseCategories(5, 'gaming');

        $product = $this->product('NewGame 100 Diamonds', 'newgame', 'gamecard', 'gaming_gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // Every noise category returns nothing.
            $mock->shouldReceive('products')
                ->with('', '', \Mockery::on(fn ($id) => str_starts_with((string) $id, 'gaming-noise-')), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);

            // "Top Up" has the real candidate.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'topup', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Top Up > NewGame > Global', 'newgame-global'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-3']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('topup', $mapping->g2g_category_id);
    }

    /**
     * The #2093 failure: "Items" (an in-game cosmetics/item picker) and "Top
     * Up" (the real diamonds top-up listing) both score zero lexically
     * against "gaming gift card" tokens, and both services have prior local
     * activity -- so before this fix the tie was broken by incidental table
     * order, not by anything about the product. "Diamonds" in the product's
     * own name is the generic, brand-agnostic signal that this is a top-up,
     * and it must now be enough to prefer "Top Up" outright: "Items" is
     * never even queried.
     */
    public function test_a_diamonds_product_prefers_top_up_over_items(): void
    {
        G2GCategory::create(['category_id' => 'items-cat', 'service_id' => 'items-svc', 'category_name' => 'Items']);
        G2GCategory::create(['category_id' => 'topup-cat', 'service_id' => 'games-svc', 'category_name' => 'Top Up']);

        // Both services already have prior activity, so the old zero-score
        // tie-break (does the service have any history at all) cannot be
        // what decides this -- only the new "diamonds implies top up"
        // keyword signal can.
        G2GProduct::create(['product_id' => 'seed-items', 'service_id' => 'items-svc', 'brand_id' => 'brand-seed-items', 'product_name' => 'Items > SomeOtherGame']);
        G2GProduct::create(['product_id' => 'seed-topup', 'service_id' => 'games-svc', 'brand_id' => 'brand-seed-topup', 'product_name' => 'Top Up > SomeOtherGame > Global']);

        $product = $this->product('Mobile Legends 56 Diamonds', 'mobile legends', 'gamecard', 'gaming_gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')
                ->with(\Mockery::any(), \Mockery::any(), 'items-cat', \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'topup-cat', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Top Up > Mobile Legends > Global', 'ml-topup'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-ml']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('topup-cat', $mapping->g2g_category_id);
        $this->assertSame('ml-topup', $mapping->g2g_product_id);
    }

    /** Same shape as Mobile Legends, a different brand -- proving nothing here is Mobile-Legends-specific. */
    public function test_a_free_fire_style_diamonds_product_also_prefers_top_up_over_items(): void
    {
        G2GCategory::create(['category_id' => 'items-cat', 'service_id' => 'items-svc', 'category_name' => 'Items']);
        G2GCategory::create(['category_id' => 'topup-cat', 'service_id' => 'games-svc', 'category_name' => 'Top Up']);

        G2GProduct::create(['product_id' => 'seed-items', 'service_id' => 'items-svc', 'brand_id' => 'brand-seed-items', 'product_name' => 'Items > SomeOtherGame']);
        G2GProduct::create(['product_id' => 'seed-topup', 'service_id' => 'games-svc', 'brand_id' => 'brand-seed-topup', 'product_name' => 'Top Up > SomeOtherGame > Global']);

        $product = $this->product('Freefire 100 + 10 Diamonds - 1 USD', 'freefire', 'gamecard', 'gaming_gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')
                ->with(\Mockery::any(), \Mockery::any(), 'items-cat', \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'topup-cat', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Top Up > Freefire > Global', 'ff-topup'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-ff']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('topup-cat', $mapping->g2g_category_id);
        $this->assertSame('ff-topup', $mapping->g2g_product_id);
    }

    /**
     * The Roblox case: nothing anywhere confidently matches, even after the
     * broader search. This must still fail safely -- no wrong guess, queued for
     * manual review -- proving the fallback doesn't force a false positive just
     * because it looked further than before.
     */
    public function test_when_no_category_matches_anywhere_it_is_still_queued_for_review_not_guessed(): void
    {
        $this->seedNoiseCategories(6, 'unknown');

        $product = $this->product('MysteryBrand 5 Points', 'mysterybrand', 'gamecard', 'gaming_gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->with('', '', \Mockery::any(), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('needs_review', $mapping->status);
        $this->assertNull($mapping->g2g_category_id);

        $this->assertDatabaseHas('marketplace_match_reviews', [
            'product_id' => $product->id,
            'status'     => MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }

    /** The shared budget must cap total category attempts, however many exist locally. */
    public function test_broad_discovery_stops_at_the_shared_category_attempt_budget(): void
    {
        // 10 zero-score, history-less categories -- more than MAX_CATEGORY_ATTEMPTS (8).
        $this->seedNoiseCategories(10, 'huge');

        $product = $this->product('BudgetBrand 5 Points', 'budgetbrand', 'gamecard', 'gaming_gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // At most 8 distinct categories may ever be searched. A 9th or 10th
            // call is not covered by any expectation and fails the test.
            $mock->shouldReceive('products')
                ->times(8)
                ->with('', '', \Mockery::on(fn ($id) => str_starts_with((string) $id, 'huge-noise-')), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('needs_review', $mapping->status);
    }

    // --------------------------------------------------- brand history (Tier 1)

    /**
     * Once any SKU of a brand has resolved to a category, a second SKU of the
     * same brand should reuse it directly rather than re-ranking or re-searching
     * -- proven here by only ever allowing one products() call.
     */
    public function test_a_second_sku_of_an_already_resolved_brand_reuses_its_category_immediately(): void
    {
        G2GCategory::create(['category_id' => 'topup', 'service_id' => 'games-svc', 'category_name' => 'Top Up']);

        // History: some earlier successful sync already cached this brand under
        // "Top Up" -- exactly what lookupG2GProductId() itself writes on success.
        G2GProduct::create([
            'product_id'   => 'knownbrand-50',
            'service_id'   => 'games-svc',
            'category_id'  => '',
            'brand_id'     => 'brand-known',
            'product_name' => 'Top Up > KnownBrand > Global',
        ]);

        $product = $this->product('KnownBrand 100 Points', 'knownbrand', 'gamecard', 'gaming_gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // Exactly one call -- the history hint, verified and accepted
            // immediately. Nothing else may be searched.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'topup', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Top Up > KnownBrand > Global', 'knownbrand-100'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-4']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('topup', $mapping->g2g_category_id);
    }

    // ---------------------------------- Tier 1 type-compatibility gate

    /**
     * The #11-shaped failure: a brand's history hint points at a real, live,
     * brand-and-region-correct listing -- just the wrong *kind* of product
     * ("Accounts" for a gift card). The base pick ("Retail Gift Cards") is
     * confident enough to distrust a history hint that shares no taxonomy word
     * with it at all, so the mismatched hint must never even be queried, and
     * resolution must fall through to the real category via Tier 2/3.
     */
    public function test_a_type_incompatible_history_hint_is_never_queried_and_falls_through(): void
    {
        G2GCategory::create(['category_id' => 'virtual_parent', 'service_id' => 'svc-1', 'category_name' => 'Gift Cards']);
        G2GCategory::create(['category_id' => 'egift', 'service_id' => 'svc-1', 'category_name' => 'eGift Cards', 'parent_id' => 'virtual_parent']);
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'svc-1', 'category_name' => 'Retail Gift Cards', 'parent_id' => 'virtual_parent']);

        // A different kind of listing for the same brand, in an unrelated
        // service -- mirrors the real "Accounts > Apple > Global" row that
        // predates this fix and has nothing to do with gift cards.
        G2GCategory::create(['category_id' => 'accounts', 'service_id' => 'accounts-svc', 'category_name' => 'Accounts']);
        G2GProduct::create([
            'product_id'   => 'faketech-account',
            'service_id'   => 'accounts-svc',
            'category_id'  => '',
            'brand_id'     => 'brand-faketech',
            'product_name' => 'Accounts > FakeTech > Global',
        ]);

        $product = $this->product('FakeTech 10 EUR', 'faketech', 'giftcard', 'gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // The type-incompatible history hint must never be queried at all.
            $mock->shouldNotReceive('products')->with('', '', 'accounts', \Mockery::any());

            // Base pick: no candidates for this brand.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'retail', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
                ]]]);

            // Sibling: the real candidate.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'egift', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Gift Cards > FakeTech > Global', 'faketech-giftcard'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-7']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('egift', $mapping->g2g_category_id);
        $this->assertSame('faketech-giftcard', $mapping->g2g_product_id);
    }

    /**
     * The gate must not become "Tier 1 is disabled": a history hint whose own
     * category shares a taxonomy word with the product's classification (a
     * genuinely same-kind listing) is still tried first and accepted directly,
     * confident base pick or not.
     */
    public function test_a_type_compatible_history_hint_still_uses_tier_one(): void
    {
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'svc-1', 'category_name' => 'Retail Gift Cards']);
        G2GCategory::create(['category_id' => 'egift', 'service_id' => 'svc-1', 'category_name' => 'eGift Cards']);

        // Same kind of listing as the product itself (a gift card) -- shares
        // "cards" with the product's own tokens, so the gate must pass it.
        G2GProduct::create([
            'product_id'   => 'faketech-egift',
            'service_id'   => 'svc-1',
            'category_id'  => '',
            'brand_id'     => 'brand-faketech',
            'product_name' => 'eGift Cards > FakeTech > Global',
        ]);

        $product = $this->product('FakeTech 15 EUR', 'faketech', 'giftcard', 'gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // Exactly one call -- the history hint, accepted immediately.
            // Neither "retail" (the base pick) nor anything else may be queried.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'egift', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('eGift Cards > FakeTech > Global', 'faketech-egift-live'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-8']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('egift', $mapping->g2g_category_id);
    }

    /**
     * The #1668-shaped failure: a cached history row points this brand at the
     * *wrong* service (a bad manual override once cached one there) -- and its
     * category name ("Subscriptions") shares no taxonomy word with this gift
     * card product at all. With a confident base pick to check it against, the
     * type-compatibility gate rejects it before ever making a live call for
     * it -- cheaper than the old behaviour (which had to ask G2G and let it
     * come back empty/wrong first), same end result: falls through to find the
     * real category instead of getting stuck.
     */
    public function test_stale_brand_history_is_rejected_by_verification_and_resolution_falls_through(): void
    {
        // The real category, findable by ordinary lexical scoring.
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'gift-svc', 'category_name' => 'Retail Gift Cards']);

        // Stale history: this brand was once (wrongly) cached under an unrelated
        // "Subscriptions" service/category -- mirrors #1668's real
        // "Top Up > Amazon > Global" row left over from a bad manual override.
        G2GProduct::create([
            'product_id'   => 'staleco-wrong',
            'service_id'   => 'subs-svc',
            'category_id'  => '',
            'brand_id'     => 'brand-stale',
            'product_name' => 'Subscriptions > StaleCo > Global',
        ]);
        G2GCategory::create(['category_id' => 'subs', 'service_id' => 'subs-svc', 'category_name' => 'Subscriptions']);

        $product = $this->product('StaleCo 20 Retail Gift Card', 'staleco', 'giftcard', 'gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // "Subscriptions" shares no word with this product's own gift-card
            // classification, and the base pick ("Retail Gift Cards") is
            // confident -- the type-compatibility gate rejects the history hint
            // locally, so it must never even be queried.
            $mock->shouldNotReceive('products')->with('', '', 'subs', \Mockery::any());

            // Falls through to the real, lexically-ranked category.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'retail', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Retail Gift Cards > StaleCo > Global', 'staleco-retail'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-5']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('retail', $mapping->g2g_category_id);
        $this->assertSame('staleco-retail', $mapping->g2g_product_id);
    }

    // --------------------------------------------------- unknown future brand

    /**
     * A brand never seen before in any tier's data: no lexical overlap with its
     * real category, no prior G2GProduct history, and its real home is under a
     * different service than the fixture's default -- proving discovery is not
     * scoped to one "usual" service, and needs no brand name in the job itself.
     */
    public function test_a_completely_novel_brand_in_an_unrelated_service_is_still_discovered(): void
    {
        // Decoys under the "usual" gift-card service -- score zero for a brand
        // whose product name shares nothing with "gift card" taxonomy words.
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'gift-svc', 'category_name' => 'Retail Gift Cards']);
        $this->seedNoiseCategories(4, 'far');

        // The real home: an entirely different service, never referenced
        // anywhere else in this fixture or in the job's own code.
        G2GCategory::create(['category_id' => 'far-flung', 'service_id' => 'brand-new-service', 'category_name' => 'Regional Vouchers']);
        G2GProduct::create(['product_id' => 'seed-2', 'service_id' => 'brand-new-service', 'brand_id' => 'brand-seed-2', 'product_name' => 'Regional Vouchers > SomeOtherBrand > Global']);

        $product = $this->product('Zynthex 30 Voucher', 'zynthex', 'giftcard', 'gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->with('', '', \Mockery::on(fn ($id) => $id !== 'far-flung'), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'far-flung', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Regional Vouchers > Zynthex > Global', 'zynthex-global'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-6']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('far-flung', $mapping->g2g_category_id);
    }

    // ------------------------------------------------- manual override priority

    /**
     * The #2771 (Steam) failure: an operator creates a MarketplaceProductOverride
     * to correct a wrong automatic match, but the mapping already has that wrong
     * id cached from before -- and the override used to only apply when
     * $g2gProductId was still empty, so the stale cached id won every time and
     * the operator's fix was silently never read. An override exists specifically
     * to correct what automatic resolution already got wrong, so it must be able
     * to overrule a cached id, not just fill in a missing one.
     */
    public function test_a_manual_override_replaces_an_already_cached_wrong_product_id(): void
    {
        $product = $this->product('WrongBrand 5 USD', 'wrongbrand', 'giftcard', 'gift_cards');

        // A previous run already (wrongly) cached this product id -- exactly the
        // stale state that used to make the override a no-op.
        $mapping = $this->mapping($product);
        $mapping->update([
            'g2g_product_id'  => 'wrong-cached-id',
            'g2g_category_id' => 'wrong-cached-category',
            'status'          => 'needs_review',
        ]);

        MarketplaceProductOverride::create([
            'marketplace'     => 'g2g',
            'product_id'      => $product->id,
            'g2g_product_id'  => 'correct-override-id',
            'g2g_product_name' => 'Gift Cards > WrongBrand Fixed > Global',
        ]);

        $this->mock(G2GService::class, function ($mock) {
            // The stale cached id must never be queried again.
            $mock->shouldNotReceive('productAttributes')->with('wrong-cached-id', \Mockery::any());

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('correct-override-id', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-override']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping->refresh();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('correct-override-id', $mapping->g2g_product_id);
    }

    /** With no override at all, a cached mapping id is still used as before -- unaffected. */
    public function test_automatic_resolution_is_unaffected_when_no_override_exists(): void
    {
        $product = $this->product('OrdinaryBrand 5 USD', 'ordinarybrand', 'giftcard', 'gift_cards');

        $mapping = $this->mapping($product);
        $mapping->update(['g2g_product_id' => 'already-cached-id']);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('already-cached-id', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-cached']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping->refresh();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('already-cached-id', $mapping->g2g_product_id);
    }

    // ------------------------------------------- duplicate-category ranking

    /**
     * The #4007 (3DMark Steam Key) shape: the same category name exists twice
     * under the same service, a leftover from G2G's taxonomy being rebuilt
     * under a new virtual parent over time. One duplicate is empty, the other
     * has the real candidates -- ranking must never let the empty one occupy
     * an attempt slot (bounded by MAX_CATEGORY_ATTEMPTS) that the populated
     * duplicate needed. A pile of unrelated noise categories pads the budget
     * so the empty duplicate would win by database order alone if the
     * cached-product-count priority weren't applied.
     *
     * The seeded cached product is a different brand than the product under
     * test (Tier 1 brand history is a separate lookup with its own,
     * out-of-scope-for-this-fix exposure to the same duplicate-name issue --
     * this test isolates rankedCategoryCandidates() alone by not tripping it).
     */
    public function test_a_populated_duplicate_category_is_preferred_over_an_empty_one_with_the_same_name(): void
    {
        G2GCategory::create(['category_id' => 'digitalpins-empty', 'service_id' => 'svc-1', 'category_name' => 'Digital Pins']);
        G2GCategory::create(['category_id' => 'digitalpins-populated', 'service_id' => 'svc-1', 'category_name' => 'Digital Pins']);

        // Only the "populated" duplicate has a cached row of its own; the
        // "empty" one genuinely has none, even though both share a service.
        G2GProduct::create([
            'product_id' => 'seed-unrelated', 'service_id' => 'svc-1', 'brand_id' => 'brand-unrelated',
            'product_name' => 'Digital Pins > SomeUnrelatedBrand > Global', 'category_id' => 'digitalpins-populated',
        ]);

        $this->seedNoiseCategories(9, 'padding');

        $product = $this->product('3DMark Steam Key GLOBAL', '3dmark', 'Game Key', 'game_keys');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')
                ->with(\Mockery::any(), \Mockery::any(), 'digitalpins-empty', \Mockery::any());

            $mock->shouldReceive('products')
                ->with('', '', \Mockery::on(fn ($id) => str_starts_with((string) $id, 'padding-noise-')), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'digitalpins-populated', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Digital Pins > 3DMark > Global', '3dmark-global-live'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-3dmark']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('digitalpins-populated', $mapping->g2g_category_id);
        $this->assertSame('3dmark-global-live', $mapping->g2g_product_id);
    }

    // ------------------------------------------------- null brand_slug (Keybin imports)

    /**
     * A Keybin-imported product can have brand_slug = null. tryCategoryCandidate()
     * used to build 'brand_name LIKE %' . $product->brand_slug . '%', which with a
     * null brand_slug is '%%' -- matching every G2GBrand row in the service and
     * handing back an arbitrary one via first(), scoping the whole search to the
     * wrong brand. A brand row is seeded specifically so it WOULD win that wildcard
     * match (and is asserted never to be queried), proving the guard, not just the
     * absence of a crash.
     */
    public function test_a_null_brand_slug_does_not_run_a_wildcard_brand_match(): void
    {
        G2GCategory::create(['category_id' => 'gamekeys', 'service_id' => 'svc-1', 'category_name' => 'Game Keys']);

        // Would win 'LIKE %%' by being first in the table if the guard were absent.
        G2GBrand::create(['service_id' => 'svc-1', 'brand_id' => 'wrong-wildcard-brand', 'brand_name' => 'Totally Unrelated Brand']);

        $product = $this->product('Mystery Key GLOBAL', '', 'Game Keys', 'game_keys');
        $product->update(['brand_slug' => null]);
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // Category-alone tier: no brand_id resolved, so the second argument
            // (brand_id) must be blank, never 'wrong-wildcard-brand'.
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'gamekeys', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Game Keys > Mystery > Global', 'mysterykey-global'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-nullbrand']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('gamekeys', $mapping->g2g_category_id);
        $this->assertSame('mysterykey-global', $mapping->g2g_product_id);
    }

    /**
     * The full #4007 shape, end to end: brand_slug null AND a duplicate
     * "Digital Pins" category (one empty, one populated) AND a decoy "Steam
     * Wallet" product that an unfiltered platform-word brand fallback would
     * have falsely matched. All three fixes (wildcard brand guard, duplicate
     * category ranking, platform-word brand filtering) have to hold together
     * for this to resolve to the correct "3DMark" candidate under the
     * populated "Digital Pins" duplicate rather than the decoy.
     */
    public function test_product_4007_shape_resolves_to_3dmark_not_the_steam_wallet_decoy(): void
    {
        G2GCategory::create(['category_id' => 'digitalpins-empty', 'service_id' => 'svc-1', 'category_name' => 'Digital Pins']);
        G2GCategory::create(['category_id' => 'digitalpins-populated', 'service_id' => 'svc-1', 'category_name' => 'Digital Pins']);

        // Would win a wildcard brand match if the guard were absent.
        G2GBrand::create(['service_id' => 'svc-1', 'brand_id' => 'wrong-wildcard-brand', 'brand_name' => 'Totally Unrelated Brand']);

        // The decoy: a real, different brand that shares the word "Steam"
        // with the local product's platform, not its brand.
        G2GProduct::create([
            'product_id' => 'seed-steam-wallet', 'service_id' => 'svc-1', 'brand_id' => 'brand-steam-wallet',
            'product_name' => 'Digital Pins > Steam Wallet > Global', 'category_id' => 'digitalpins-populated',
        ]);

        $this->seedNoiseCategories(9, 'padding4007');

        $product = $this->product('3DMark Steam Key GLOBAL', '', 'Game Key', 'game_keys');
        $product->update(['brand_slug' => null]);
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')
                ->with(\Mockery::any(), \Mockery::any(), 'digitalpins-empty', \Mockery::any());

            $mock->shouldReceive('products')
                ->with('', '', \Mockery::on(fn ($id) => str_starts_with((string) $id, 'padding4007-noise-')), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'digitalpins-populated', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Digital Pins > Steam Wallet > Global', 'steam-wallet-live'),
                    $this->candidate('Digital Pins > 3DMark > Global', '3dmark-global-live'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-3dmark-4007']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('digitalpins-populated', $mapping->g2g_category_id);
        $this->assertSame('3dmark-global-live', $mapping->g2g_product_id);
    }

    // ------------------------------------------- "key" gift-card false signal

    /** @return array{category: ?object, score: float, confident: bool} */
    private function resolveCategory(Product $product): array
    {
        $job = new SyncProductToG2GJob($product);

        return (new \ReflectionMethod($job, 'resolveG2GCategory'))->invoke($job, $product);
    }

    private function signalTokens(Product $product): array
    {
        $job = new SyncProductToG2GJob($product);

        return (new \ReflectionMethod($job, 'categorySignalTokens'))->invoke($job, $product);
    }

    /** The same tokenOverlapScore() rankedCategoryCandidates() itself ranks by, for one category name against $product's own signal tokens. */
    private function tokenOverlap(Product $product, string $categoryName): float
    {
        $job = new SyncProductToG2GJob($product);

        $tokenize = new \ReflectionMethod($job, 'tokenize');
        $overlap  = new \ReflectionMethod($job, 'tokenOverlapScore');

        return $overlap->invoke($job, $this->signalTokens($product), $tokenize->invoke($job, $categoryName));
    }

    /**
     * "key"/"keys" was once a GIFT_CARD_SIGNAL_KEYWORDS word, so any product
     * whose name said "Steam Key" injected "gift"/"cards" from its NAME --
     * a false signal, since a game activation key is not a gift card by
     * wording. That word was removed for exactly that reason, and this test
     * used to assert no gift-card vocabulary was ever injected for a Game
     * Key at all.
     *
     * That turned out to be the wrong fix for the live catalogue, not just
     * the wrong fix for the name-keyword path: G2G's own cached products
     * confirm real Steam/PC game keys are catalogued under "Gift Cards"
     * taxonomy ("Gift Cards > <Title> PC - Steam > Global"), so a Game Key
     * carrying NO gift-card signal at all couldn't find its real category
     * either -- it fell back to whatever happened to share the literal word
     * "game" (e.g. "Game Coaching"), a worse guess than Gift Cards.
     *
     * categorySignalTokens() now injects "gift"/"cards" for every Game Key
     * unconditionally, gated on store_category rather than on the name
     * ("key" is still never added back to GIFT_CARD_SIGNAL_KEYWORDS itself,
     * so every other category's name-keyword path is unaffected).
     */
    public function test_a_steam_key_product_carries_the_gift_card_signal_and_outranks_game_coaching(): void
    {
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'svc-1', 'category_name' => 'Retail Gift Cards']);
        G2GCategory::create(['category_id' => 'coaching', 'service_id' => 'svc-2', 'category_name' => 'Game Coaching']);

        $product = $this->product(
            'Street Fighter 6: Year 2 Ultimate Pass (PC) - Steam Key - ROW',
            'street-fighter-6',
            'Game Key',
            'game_keys'
        );

        $tokens = $this->signalTokens($product);
        $this->assertContains('gift', $tokens, 'a Game Key must carry the Gift Cards vocabulary -- that is its real G2G taxonomy');
        $this->assertContains('cards', $tokens);

        $retail   = $this->tokenOverlap($product, 'Retail Gift Cards');
        $coaching = $this->tokenOverlap($product, 'Game Coaching');

        $this->assertGreaterThan(
            $coaching,
            $retail,
            '"Retail Gift Cards" must now outrank "Game Coaching" -- the false guess the old, signal-less token set produced'
        );
    }

    /**
     * categorySignalTokens()'s Game-Key gift/cards injection exists only to
     * steer rankedCategoryCandidates()'s own search order (proven above).
     * resolveG2GCategory() -- the single-shot diagnostic score behind the
     * "closest guess was X at Y" message in CategoryUnresolvedException --
     * must not be inflated by it: that injection is identical for every
     * Game Key regardless of the actual title, so letting it feed this
     * score would always report "Retail Gift Cards at 0.33" for every
     * unresolved Game Key, a constant that isn't actually a closer guess
     * for any specific one of them, and could satisfy CATEGORY_CONFIDENT
     * for reasons unrelated to the product in question.
     */
    public function test_resolve_g2g_category_does_not_report_retail_gift_cards_from_the_game_key_ranking_signal_alone(): void
    {
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'svc-1', 'category_name' => 'Retail Gift Cards']);
        G2GCategory::create(['category_id' => 'coaching', 'service_id' => 'svc-2', 'category_name' => 'Game Coaching']);

        $product = $this->product(
            '#Drive Rally (PC) - Steam Key - GLOBAL',
            'drive-rally',
            'Game Key',
            'game_keys'
        );

        // The ranking signal itself is untouched -- categorySignalTokens()
        // must still carry gift/cards, so rankedCategoryCandidates()'s own
        // search order is unaffected by this change.
        $tokens = $this->signalTokens($product);
        $this->assertContains('gift', $tokens);
        $this->assertContains('cards', $tokens);

        // But resolveG2GCategory()'s own diagnostic score must not see that
        // injection: without it, "Retail Gift Cards" scores zero (no shared
        // token with 'game'/'keys'/'key'), the same as it always did before
        // either Game Key fix existed.
        $resolved = $this->resolveCategory($product);

        $this->assertNotSame(
            'Retail Gift Cards',
            $resolved['category']?->category_name,
            'the diagnostic "closest guess" must not be driven purely by the ranking-only gift/cards injection'
        );
        $this->assertNotEqualsWithDelta(
            0.33,
            $resolved['score'],
            0.001,
            'resolveG2GCategory() must not report the constant 0.33 score the injected tokens alone would produce'
        );
    }

    /**
     * Removing the false signal must not remove the ability to find a real
     * category for a Game Key product -- it never lexically matches "Digital
     * Pins" either (zero word overlap, same as Free Fire/Mobile Legends
     * scored zero against "Top Up"), so this proves the existing
     * broad-discovery tier (cached-product-history ranking) still carries a
     * Steam-key-style product through to a confident match end to end,
     * exactly the mechanism already proven generic elsewhere in this file.
     */
    public function test_a_game_key_product_still_resolves_via_broad_discovery(): void
    {
        G2GCategory::create(['category_id' => 'digitalpins', 'service_id' => 'games-svc', 'category_name' => 'Digital Pins']);
        G2GProduct::create(['product_id' => 'seed-pins', 'service_id' => 'games-svc', 'brand_id' => 'brand-seed-pins', 'product_name' => 'Digital Pins > SomeOtherGame > Global']);

        $this->seedNoiseCategories(6, 'keyfighter');

        $product = $this->product(
            'Street Fighter 6: Year 2 Ultimate Pass (PC) - Steam Key - ROW',
            'street-fighter-6',
            'Game Key',
            'game_keys'
        );
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->with('', '', \Mockery::on(fn ($id) => str_starts_with((string) $id, 'keyfighter-noise-')), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'digitalpins', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Digital Pins > Street Fighter 6 > ROW', 'sf6-digitalpins-live'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-sf6']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('digitalpins', $mapping->g2g_category_id);
        $this->assertSame('sf6-digitalpins-live', $mapping->g2g_product_id);
    }

    /**
     * The Game Key signal added to categorySignalTokens() is gated strictly
     * on store_category === GAME_KEYS. A non-Game-Key product whose name
     * carries none of the generic gift-card signal words must still get no
     * "gift"/"cards" tokens at all -- proving the new branch cannot leak
     * into any other category's resolution, including a "key"-named top-up
     * or gift card product that isn't actually a Game Key.
     */
    public function test_a_non_game_key_product_never_gets_the_gift_card_signal_from_the_game_key_branch(): void
    {
        foreach (
            [
                ['SomeBrand 500 Diamonds Top Up', 'somebrand', 'top_up', 'top_up'],
                ['SomeBrand 50 USD Gift Card', 'somebrand', 'giftcard', 'gift_cards'],
                ['SomeBrand Premium Account', 'somebrand', 'account', 'other'],
                ['SomeBrand Pro License Key', 'somebrand', 'software', 'software'],
            ] as [$name, $brandSlug, $category, $storeCategory]
        ) {
            $product = $this->product($name, $brandSlug, $category, $storeCategory);

            $tokens = $this->signalTokens($product);

            $this->assertSame(
                in_array('gift', $tokens, true) && in_array('cards', $tokens, true),
                str_contains(strtolower($name), 'gift'),
                "\"{$name}\" (store_category={$storeCategory}) must not gain the gift-card signal from the Game Key branch"
            );
        }
    }

    /**
     * Only "key"/"keys" were removed from the gift-card signal list --
     * "gift", "voucher"/"vouchers", "wallet" and "pin"/"pins" still work
     * exactly as before, generically, for any brand.
     */
    public function test_gift_voucher_wallet_and_pin_still_inject_the_gift_card_signal(): void
    {
        foreach (['wallet', 'voucher', 'pin', 'gift'] as $word) {
            $product = $this->product("SomeBrand 10 USD {$word}", 'somebrand', 'other', 'other');

            $tokens = $this->signalTokens($product);

            $this->assertContains('gift', $tokens, "\"{$word}\" in the name must still inject the gift-card signal");
            $this->assertContains('cards', $tokens);
        }
    }

    /**
     * End-to-end proof the surviving signal words still carry a product all
     * the way to a confident match, not just into the token set: a product
     * whose own category/store_category say nothing about gift cards is
     * still found under "eGift Cards" purely because its name says "wallet".
     */
    public function test_a_wallet_named_product_still_resolves_to_a_gift_card_category_end_to_end(): void
    {
        G2GCategory::create(['category_id' => 'virtual_parent', 'service_id' => 'svc-1', 'category_name' => 'Gift Cards']);
        G2GCategory::create(['category_id' => 'egift', 'service_id' => 'svc-1', 'category_name' => 'eGift Cards', 'parent_id' => 'virtual_parent']);
        G2GCategory::create(['category_id' => 'retail', 'service_id' => 'svc-1', 'category_name' => 'Retail Gift Cards', 'parent_id' => 'virtual_parent']);

        $product = $this->product('NewWalletBrand Wallet 25 EUR', 'newwalletbrand', 'other', 'other');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'retail', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
                ]]]);

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'egift', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Gift Cards > NewWalletBrand > Global', 'newwalletbrand-global'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-wallet']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('egift', $mapping->g2g_category_id);
    }

    // ------------------------------------------- brand-slug normalization

    /**
     * The Free Fire defect: our own brand_slug drops the space a multi-word
     * G2G brand keeps ("freefire" vs "Free Fire"). Confirmed live that G2G's
     * own brand was genuinely cached, correctly, under the right service,
     * and a plain SQL LIKE never matched it -- the whole search fell back to
     * an unscoped, budget-exhausting category-alone search instead. Proven
     * here by asserting the live products() call is brand-scoped
     * (brand_id present), not the blank-brand fallback shape.
     */
    public function test_a_brand_slug_missing_a_space_still_finds_its_g2g_brand(): void
    {
        G2GBrand::create(['service_id' => 'games-svc', 'brand_id' => 'brand-freefire', 'brand_name' => 'Free Fire']);

        $product = $this->product('Free Fire 100 Diamonds', 'freefire', 'gamecard', 'gaming_gift_cards');
        $category = G2GCategory::create(['category_id' => 'topup', 'service_id' => 'games-svc', 'category_name' => 'Top Up']);

        // Isolated to exactly what this fix changes -- the brand_id
        // tryCategoryCandidate() resolves -- rather than a full dispatch,
        // which would also depend on G2GProductMatcher's own separate,
        // unrelated scoring of the returned candidate list.
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')->andReturn(['payload' => ['product_list' => []]]);
        });

        $job     = new SyncProductToG2GJob($product);
        $tried   = [];
        $attempt = (new \ReflectionMethod($job, 'tryCategoryCandidate'))
            ->invokeArgs($job, [app(G2GService::class), $product, $category, &$tried]);

        $this->assertSame('brand-freefire', $attempt['brand_id'], 'A brand_slug missing the space G2G\'s own name keeps must still resolve to the cached brand');
    }

    /** The reverse direction still works too -- a brand_slug that is a shorter prefix of G2G's own longer, space-separated name. */
    public function test_a_brand_slug_shorter_than_the_g2g_brand_name_still_matches(): void
    {
        G2GBrand::create(['service_id' => 'svc-1', 'brand_id' => 'brand-psn', 'brand_name' => 'PlayStation Network']);

        $product  = $this->product('PlayStation Network Gift Card 10 EUR', 'playstation', 'giftcard', 'gift_cards');
        $category = G2GCategory::create(['category_id' => 'giftcards', 'service_id' => 'svc-1', 'category_name' => 'Gift Cards']);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')->andReturn(['payload' => ['product_list' => []]]);
        });

        $job     = new SyncProductToG2GJob($product);
        $tried   = [];
        $attempt = (new \ReflectionMethod($job, 'tryCategoryCandidate'))
            ->invokeArgs($job, [app(G2GService::class), $product, $category, &$tried]);

        $this->assertSame('brand-psn', $attempt['brand_id']);
    }

    /** Normalization must never make two genuinely different brands agree -- unrelated brands must still fail to match. */
    public function test_normalization_does_not_make_unrelated_brands_match(): void
    {
        G2GBrand::create(['service_id' => 'svc-1', 'brand_id' => 'brand-other', 'brand_name' => 'Totally Different Brand']);

        $product  = $this->product('SomeBrand 10 EUR', 'somebrand', 'giftcard', 'gift_cards');
        $category = G2GCategory::create(['category_id' => 'giftcards', 'service_id' => 'svc-1', 'category_name' => 'Gift Cards']);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')->andReturn(['payload' => ['product_list' => []]]);
        });

        $job     = new SyncProductToG2GJob($product);
        $tried   = [];
        $attempt = (new \ReflectionMethod($job, 'tryCategoryCandidate'))
            ->invokeArgs($job, [app(G2GService::class), $product, $category, &$tried]);

        $this->assertNull($attempt['brand_id'], 'Normalization must never make two genuinely unrelated brands agree');
    }

    // ------------------------------------------- Tier 2/3 category type compatibility

    /**
     * The Mobile Legends defect: "Items > Mobile Legends" scored as a real
     * G2G candidate for a Diamonds top-up, but its live attribute schema is
     * an in-game item/skin gifting list with no denomination at all -- a
     * genuinely different kind of listing, confirmed live. "Items" is
     * skipped outright for a product whose own classification shows no
     * item/skin signal, so the search reaches the real "Top Up" category
     * that follows it instead.
     */
    public function test_an_item_gifting_category_is_skipped_for_a_diamonds_top_up(): void
    {
        G2GCategory::create(['category_id' => 'items', 'service_id' => 'items-svc', 'category_name' => 'Items']);
        G2GCategory::create(['category_id' => 'topup', 'service_id' => 'games-svc', 'category_name' => 'Top Up']);

        // Both score zero lexically and both have service history -- without
        // the type-compatibility check, ranking order alone could still
        // reach "Items" first.
        G2GProduct::create(['product_id' => 'seed-items', 'service_id' => 'items-svc', 'brand_id' => 'brand-seed-items', 'product_name' => 'Items > SomeOtherGame']);
        G2GProduct::create(['product_id' => 'seed-topup', 'service_id' => 'games-svc', 'brand_id' => 'brand-seed-topup', 'product_name' => 'Top Up > SomeOtherGame > Global']);

        $product = $this->product('Mobile Legends 278 Diamonds', 'mobile legends', 'gamecard', 'gaming_gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            // "Items" must never even be queried -- skipped before a search
            // attempt is spent on it, not merely scored low.
            $mock->shouldNotReceive('products')->with(\Mockery::any(), \Mockery::any(), 'items', \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'topup', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Top Up > Mobile Legends > Global', 'ml-topup'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-ml']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('topup', $mapping->g2g_category_id);
    }

    /**
     * The Google defect: "Accounts > Google" scored as a candidate for a
     * plain gift card, but its live schema is exclusively subscription
     * account tiers -- no gift-card balance option exists there at all.
     * Skipped for a product with no account/subscription signal of its own.
     */
    public function test_an_account_subscription_category_is_skipped_for_a_plain_gift_card(): void
    {
        G2GCategory::create(['category_id' => 'accounts', 'service_id' => 'accounts-svc', 'category_name' => 'Accounts']);
        G2GCategory::create(['category_id' => 'giftcards', 'service_id' => 'gift-svc', 'category_name' => 'Gift Cards']);

        G2GProduct::create(['product_id' => 'seed-accounts', 'service_id' => 'accounts-svc', 'brand_id' => 'brand-seed-accounts', 'product_name' => 'Accounts > SomeOtherBrand > Global']);
        G2GProduct::create(['product_id' => 'seed-giftcards', 'service_id' => 'gift-svc', 'brand_id' => 'brand-seed-giftcards', 'product_name' => 'Gift Cards > SomeOtherBrand > Global']);

        $product = $this->product('NewBrand 10 EUR', 'newbrand', 'giftcard', 'gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldNotReceive('products')->with(\Mockery::any(), \Mockery::any(), 'accounts', \Mockery::any());

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'giftcards', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Gift Cards > NewBrand > Global', 'newbrand-global'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-newbrand']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('giftcards', $mapping->g2g_category_id);
    }

    /**
     * The gate must not become "Accounts/Items are never reachable at
     * all": a product whose own classification genuinely signals that kind
     * (an account-type local category) must still be able to reach it.
     */
    public function test_an_account_category_still_resolves_for_a_genuinely_account_type_product(): void
    {
        G2GCategory::create(['category_id' => 'accounts', 'service_id' => 'accounts-svc', 'category_name' => 'Accounts']);

        $product = $this->product('NewBrand Premium Account', 'newbrand', 'account', 'gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'accounts', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Accounts > NewBrand > Global', 'newbrand-account'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-account']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('accounts', $mapping->g2g_category_id);
    }

    /**
     * The core regression guard: zero-lexical-overlap categories with an
     * ordinary name must still be reachable exactly as before -- the type
     * gate only ever intervenes for a category whose name specifically
     * claims to be an account/subscription or item/skin listing.
     */
    public function test_zero_overlap_broad_discovery_to_an_ordinary_category_is_unaffected(): void
    {
        G2GCategory::create(['category_id' => 'topup', 'service_id' => 'games-svc', 'category_name' => 'Top Up']);
        G2GProduct::create(['product_id' => 'seed-1', 'service_id' => 'games-svc', 'brand_id' => 'brand-seed-1', 'product_name' => 'Top Up > SomeOtherBrand > Global']);

        $this->seedNoiseCategories(5, 'gaming2');

        $product = $this->product('NewGame 100 Diamonds', 'newgame', 'gamecard', 'gaming_gift_cards');
        $this->mapping($product);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->with('', '', \Mockery::on(fn ($id) => str_starts_with((string) $id, 'gaming2-noise-')), \Mockery::any())
                ->andReturn(['payload' => ['product_list' => []]]);

            $mock->shouldReceive('products')
                ->once()
                ->with('', '', 'topup', \Mockery::any())
                ->andReturn(['payload' => ['product_list' => [
                    $this->candidate('Top Up > NewGame > Global', 'newgame-global'),
                ]]]);

            $mock->shouldReceive('productAttributes')->once()->andReturn(['payload' => ['attribute_group_list' => []]]);
            $mock->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => 'offer-newgame']]);
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping = G2GProductMapping::where('product_id', $product->id)->first();
        $this->assertSame('synced', $mapping->status, $mapping->error ?? '');
        $this->assertSame('topup', $mapping->g2g_category_id);
    }
}
