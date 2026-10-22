<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * tryCategoryCandidate()'s local brand lookup used raw substring
 * containment, which produced two kinds of defect:
 *
 *   - False positives: a short, unrelated G2G brand hiding inside a
 *     longer local string ("SACO" inside "...cor[sa][co]mpetizione...",
 *     "Ultimate" inside "assetto corsa ultimate edition").
 *   - False negatives: a genuinely correct brand rejected because local
 *     and remote each carry their own, different trailing decoration
 *     ("Batman Arkham City GOTY Edition" vs G2G's own
 *     "Batman Arkham City GOTY PC Steam").
 *
 * brandDiscoveryMatches() replaces containment with exact collapsed-key
 * equality (unchanged for "freefire" vs "Free Fire") falling back to
 * localBrandTokenCoverage() -- shared tokens / LOCAL token count, at
 * least 0.5 -- deliberately NOT G2GProductMatcher::brandSimilarity()'s
 * own symmetric shared/max(local,remote) floor, which would itself
 * reject the already-working Trailmakers/Spintires/Grim Dawn/Tricky
 * Towers discoveries (see localBrandTokenCoverage()'s own docblock).
 *
 * Every case here is run through the real, unmocked tryCategoryCandidate()
 * so this proves the actual brand_id selected, not just the comparison
 * function in isolation.
 */
class G2GBrandDiscoveryTokenCoverageTest extends TestCase
{
    use RefreshDatabase;

    private const SERVICE_ID = 'svc-giftcards';

    private function gameKeyProduct(string $name, string $brandSlug): Product
    {
        $product = Product::create([
            'slug'           => str($name)->slug()->value(),
            'name'           => $name,
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => $brandSlug,
            'platform'       => 'Steam',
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
            'slug'           => str($name)->slug()->value(),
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

    private function retailGiftCardsCategory(): G2GCategory
    {
        return G2GCategory::create([
            'category_id'   => 'retail',
            'service_id'    => self::SERVICE_ID,
            'category_name' => 'Retail Gift Cards',
        ]);
    }

    private function tryCandidate(Product $product, G2GCategory $category): array
    {
        $job   = new SyncProductToG2GJob($product);
        $tried = [];

        return (new \ReflectionMethod($job, 'tryCategoryCandidate'))
            ->invokeArgs($job, [app(G2GService::class), $product, $category, &$tried]);
    }

    /** Resolves just the brand lookup -- no live search needed, no G2GService mock required. */
    private function resolvedBrandId(Product $product, string $remoteBrandName): ?string
    {
        $category = $this->retailGiftCardsCategory();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'target-brand', 'brand_name' => $remoteBrandName]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')->andReturn(['payload' => ['product_list' => []]]);
        });

        $result = $this->tryCandidate($product, $category);

        return $result['brand_id'];
    }

    // -------------------------------------------------- a) freefire <-> Free Fire

    public function test_freefire_matches_free_fire_via_exact_collapsed_key(): void
    {
        $product = $this->nonGameKeyProduct('Freefire 100 Diamonds', 'freefire');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Free Fire'));
    }

    // -------------------------------------------------- b) SACO <-> Assetto Corsa Competizione

    public function test_saco_does_not_match_assetto_corsa_competizione(): void
    {
        $product = $this->gameKeyProduct('Assetto Corsa Competizione Steam Key GLOBAL', 'bandai namco');

        $this->assertNull($this->resolvedBrandId($product, 'SACO'));
    }

    // -------------------------------------------------- c) Ultimate <-> Assetto Corsa Ultimate Edition

    public function test_ultimate_does_not_match_assetto_corsa_ultimate_edition(): void
    {
        $product = $this->gameKeyProduct('Assetto Corsa Ultimate Edition Steam Key GLOBAL', 'imgn pro');

        $this->assertNull($this->resolvedBrandId($product, 'Ultimate'));
    }

    // -------------------------------------------------- d) Batman Arkham City GOTY Edition <-> ...GOTY PC Steam

    public function test_batman_arkham_city_goty_edition_matches_goty_pc_steam_despite_diverging_decoration(): void
    {
        $product = $this->gameKeyProduct('Batman: Arkham City GOTY Edition (PC) - Steam Key - GLOBAL', 'feral interactive mac');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Batman Arkham City GOTY PC Steam'));
    }

    // -------------------------------------------------- existing successful Game Key cases

    public function test_trailmakers_still_matches_its_platform_decorated_remote_brand(): void
    {
        $product = $this->gameKeyProduct('Trailmakers Steam Key GLOBAL', 'flashbulb');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Trailmakers PC - Steam'));
    }

    public function test_spintires_still_matches_its_subtitled_platform_decorated_remote_brand(): void
    {
        $product = $this->gameKeyProduct('Spintires Steam Key GLOBAL', 'imgn pro');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Spintires: MudRunner PC - Steam'));
    }

    public function test_grim_dawn_still_matches_its_platform_decorated_remote_brand(): void
    {
        $product = $this->gameKeyProduct('Grim Dawn Steam Key GLOBAL', 'crate entertainment');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Grim Dawn PC - Steam'));
    }

    public function test_tricky_towers_still_matches_its_platform_decorated_remote_brand(): void
    {
        $product = $this->gameKeyProduct('Tricky Towers Steam Key GLOBAL', 'weirdbeard');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Tricky Towers PC - Steam'));
    }

    // -------------------------------------------------- existing non-Game-Key publisher behavior

    public function test_amazon_publisher_lookup_still_matches_exactly(): void
    {
        $product = $this->nonGameKeyProduct('Amazon 50 USD', 'amazon');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Amazon'));
    }

    public function test_razer_publisher_lookup_still_matches_via_token_coverage(): void
    {
        $product = $this->nonGameKeyProduct('Razer Gold 10 USD', 'razer');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Razer Gold'));
    }

    public function test_zalando_publisher_lookup_still_matches_exactly(): void
    {
        $product = $this->nonGameKeyProduct('Zalando 25 EUR', 'zalando');

        $this->assertSame('target-brand', $this->resolvedBrandId($product, 'Zalando'));
    }

    // -------------------------------------------------- short false-positive brand "R"

    public function test_a_one_letter_brand_r_does_not_match_an_unrelated_publisher_string(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL', 'the fun pimps entertainment llc');

        $this->assertNull($this->resolvedBrandId($product, 'R'));
    }
}
