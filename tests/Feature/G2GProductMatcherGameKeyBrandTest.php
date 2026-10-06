<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\G2GProductMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * G2GProductMatcher::parseLocalProduct() used to score a Game Key against its
 * publisher brand_slug ("hello games") rather than its title, so
 * brandSimilarity() found no shared tokens with G2G's own title-branded
 * candidates ("No Man's Sky") and rejected the correct one outright -- every
 * Game Key failed automatic matching and landed in manual review, even when
 * tryCategoryCandidate() had already fetched exactly the right candidate.
 *
 * These tests call G2GProductMatcher::match() directly and unmocked, so they
 * actually exercise parseLocalProduct()/score()/brandSimilarity() rather than
 * a stubbed result -- the gap the existing G2GGameKeyBrandFallbackTest left,
 * since every case there mocks match() itself.
 */
class G2GProductMatcherGameKeyBrandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_game_key_matches_its_title_even_though_brand_slug_is_the_publisher(): void
    {
        $product = Product::create([
            'slug'           => 'no-mans-sky-steam-key-global',
            'name'           => "No Man's Sky Steam Key GLOBAL",
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => 'hello games',
            'platform'       => 'Steam',
            'region_code'    => 'GLOBAL',
        ]);

        $candidates = [
            ['product_id' => 'g2g-no-mans-sky', 'product_name' => "No Man's Sky"],
        ];

        $result = app(G2GProductMatcher::class)->match($product, $candidates);

        $this->assertTrue($result['confident'], $result['reason']);
        $this->assertSame('g2g-no-mans-sky', $result['product']['product_id'] ?? null);
    }

    public function test_a_game_key_still_rejects_an_unrelated_title_candidate(): void
    {
        $product = Product::create([
            'slug'           => 'no-mans-sky-steam-key-global-2',
            'name'           => "No Man's Sky Steam Key GLOBAL",
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => 'hello games',
            'platform'       => 'Steam',
            'region_code'    => 'GLOBAL',
        ]);

        $candidates = [
            ['product_id' => 'g2g-unrelated', 'product_name' => 'Cities: Skylines'],
        ];

        $result = app(G2GProductMatcher::class)->match($product, $candidates);

        $this->assertFalse($result['confident']);
        $this->assertNull($result['product']);
    }

    public function test_a_gift_card_still_scores_against_brand_slug_not_the_product_title(): void
    {
        // The name's own wording points at "Amazon" (deliberately, to prove
        // the title is never consulted for a non-Game-Key category) while
        // brand_slug -- the real signal -- says "razer".
        $product = Product::create([
            'slug'           => 'razer-gold-50-eur',
            'name'           => 'Amazon Store Credit 50 EUR',
            'category'       => 'Gift Card',
            'store_category' => 'gift_cards',
            'brand_slug'     => 'razer',
        ]);

        // If scoring ever used the title instead of brand_slug for this
        // category, this candidate (matching the name's wording) would
        // wrongly become a confident match.
        $titleMatchingCandidate = [
            ['product_id' => 'g2g-wrong', 'product_name' => 'Amazon'],
        ];

        $result = app(G2GProductMatcher::class)->match($product, $titleMatchingCandidate);

        $this->assertFalse($result['confident']);
        $this->assertNull($result['product']);

        // The genuine brand_slug-branded candidate still matches confidently,
        // proving brand_slug is still what scoring actually uses here.
        $brandMatchingCandidate = [
            ['product_id' => 'g2g-razer', 'product_name' => 'Razer Gold'],
        ];

        $result = app(G2GProductMatcher::class)->match($product, $brandMatchingCandidate);

        $this->assertTrue($result['confident'], $result['reason']);
        $this->assertSame('g2g-razer', $result['product']['product_id'] ?? null);
    }
}
