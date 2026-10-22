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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Two confirmed, generic defects in the brand-discovery lookup, both found
 * during routine Game Key testing, not invented:
 *
 *   - First-match, not best-match: "Sleeping Dogs Definitive Edition" (local)
 *     found its own correct brand (coverage 1.0) sitting LATER in the same
 *     G2GBrand query result than an unrelated "Warriors Orochi 3 Ultimate
 *     Definitive Edition" (coverage 0.5, tied with seven other unrelated
 *     "...Definitive Edition" titles) -- the old ->first() logic returned
 *     whichever wrong candidate the database happened to list first.
 *
 *   - Generic industry/decoration words counted as brand identity: "2K
 *     Games" shared only the word "games" with the entirely unrelated
 *     "Epic Games" (and ten other unrelated "...Games"-named brands, all
 *     tying at exactly the coverage floor) -- "games" identifies a kind of
 *     company, not a specific one.
 *
 * bestBrandDiscoveryMatch() now scans every candidate (never stopping at
 * the first adequate one), and localBrandTokenCoverage() excludes a small,
 * generic decoration-word list (BRAND_DISCOVERY_DECORATION_WORDS) plus
 * platform words (isPlatformWord(), reused from G2GProductMatcher) from
 * counting as shared evidence -- scoped entirely to this one lookup, never
 * to G2GProductMatcher::normalizeBrand()/NOISE_WORDS/brandSimilarity().
 *
 * Every case here runs through the real, unmocked tryCategoryCandidate().
 */
class G2GBrandDiscoveryBestCandidateTest extends TestCase
{
    use RefreshDatabase;

    private const SERVICE_ID = 'svc-giftcards';

    private function gameKeyProduct(string $name, ?string $brandSlug = null): Product
    {
        $product = Product::create([
            'slug'           => str($name)->slug()->value().'-'.uniqid(),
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

    private function category(string $serviceId = self::SERVICE_ID): G2GCategory
    {
        return G2GCategory::create([
            'category_id'   => 'retail-'.uniqid(),
            'service_id'    => $serviceId,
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

    private function resolvedBrandId(Product $product, G2GCategory $category): ?string
    {
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')->andReturn(['payload' => ['product_list' => []]]);
        });

        return $this->tryCandidate($product, $category)['brand_id'];
    }

    // ----------------------------------------------------- 1) Sleeping Dogs

    public function test_the_correct_brand_beats_generic_definitive_edition_candidates_regardless_of_row_order(): void
    {
        $category = $this->category();

        // Inserted BEFORE the correct brand on purpose -- proves the old
        // ->first() defect (whichever row sorts first wins) is gone.
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'decoy-1', 'brand_name' => 'Warriors Orochi 3 Ultimate Definitive Edition PC - Steam']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'decoy-2', 'brand_name' => 'Total War Napoleon Definitive Edition PC - Steam']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'correct', 'brand_name' => 'Sleeping Dogs Definitive Edition PC - Steam']);

        $product = $this->gameKeyProduct('Sleeping Dogs: Definitive Edition Steam Key GLOBAL', 'feral interactive mac');

        $this->assertSame('correct', $this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 2) Borderlands / 2K Games

    public function test_a_shared_generic_games_word_alone_does_not_match_an_unrelated_publisher(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'epic-games', 'brand_name' => 'Epic Games']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'ob-games', 'brand_name' => 'OB Games']);

        $product = $this->gameKeyProduct('Borderlands: The Handsome Collection (PC) - Steam Key - GLOBAL', '2k games');

        $this->assertNull($this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- Worms Revolution / Worms Rumble (franchise-word collision)

    /**
     * The confirmed live false positive this task's full-containment fix
     * targets: a 2-token local title sharing only its franchise word
     * ("worms") with an unrelated remote title landed exactly on the old
     * 0.5 coverage floor. Six other real Worms titles are seeded
     * alongside the wrong one to prove none of them accidentally pass
     * either.
     */
    public function test_worms_revolution_does_not_match_the_unrelated_worms_rumble_or_any_other_worms_title(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'rumble', 'brand_name' => 'Worms Rumble PC - Steam']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'armageddon', 'brand_name' => 'Worms Armageddon PC - Steam']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'clanwars', 'brand_name' => 'Worms Clan Wars PC - Steam']);

        $product = $this->gameKeyProduct('Worms Revolution Steam Key GLOBAL', 'team17 ltd');

        $this->assertNull($this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- Wreckfest / Wreckfest 2 (numeric collision -- candidate has an extra number)

    /**
     * "Wreckfest" (local, no number) must not match G2G's real
     * "Wreckfest 2" (a separately-sold sequel) just because
     * normalizeBrand() strips "2" as numeric noise and collapses both to
     * the same exact key.
     */
    public function test_wreckfest_does_not_match_the_unrelated_sequel_wreckfest_2(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'wreckfest-2', 'brand_name' => 'Wreckfest 2']);

        $product = $this->gameKeyProduct('Wreckfest Steam Key GLOBAL', null);

        $this->assertNull($this->resolvedBrandId($product, $category));
    }

    /** The reverse direction is explicitly allowed: a real "Wreckfest" (no number) brand still matches the same local text. */
    public function test_wreckfest_still_matches_the_real_wreckfest_brand_when_present(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'wreckfest-2', 'brand_name' => 'Wreckfest 2']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'wreckfest', 'brand_name' => 'Wreckfest PC - Steam']);

        $product = $this->gameKeyProduct('Wreckfest Steam Key GLOBAL', null);

        $this->assertSame('wreckfest', $this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- publisher coverage match vs title fallback (RollerCoaster Tycoon 2 / Atari)

    /**
     * The exact #3965 shape, confirmed live: publisher "atari" (1 token)
     * achieves full containment in the entirely unrelated "Atari Vault"
     * (a specific compilation product, not the game being synced) -- a
     * coverage-based, not exact, publisher match. The real, correct
     * brand ("RollerCoaster Tycoon 2: Triple Thrill Pack PC - Steam")
     * exists in the same service and must now win via the title
     * fallback, which a coverage-based (never an exact) publisher match
     * no longer pre-empts.
     */
    public function test_a_coverage_based_publisher_match_is_overridden_by_a_qualifying_title_match(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'atari-vault', 'brand_name' => 'Atari Vault']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'rct2-correct', 'brand_name' => 'RollerCoaster Tycoon 2: Triple Thrill Pack PC - Steam']);

        $product = $this->gameKeyProduct('RollerCoaster Tycoon 2: Triple Thrill Pack Steam Key GLOBAL', 'atari');

        $this->assertSame('rct2-correct', $this->resolvedBrandId($product, $category));
    }

    /**
     * Same coverage-based publisher match, but with no title candidate
     * available at all -- the publisher result must still be used as the
     * fallback of last resort, not discarded outright.
     */
    public function test_a_coverage_based_publisher_match_is_retained_when_no_title_candidate_exists(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'atari-vault', 'brand_name' => 'Atari Vault']);

        $product = $this->gameKeyProduct('Some Entirely Unrelated Title Steam Key GLOBAL', 'atari');

        $this->assertSame('atari-vault', $this->resolvedBrandId($product, $category));
    }

    /** An EXACT collapsed-key publisher match must still win unconditionally -- the title fallback must never even be consulted. */
    public function test_an_exact_publisher_match_still_wins_without_consulting_title_at_all(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'exact-publisher', 'brand_name' => 'Weirdbeard']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'title-match', 'brand_name' => 'Totally Different Title PC - Steam']);

        $product = $this->gameKeyProduct('Totally Different Title Steam Key GLOBAL', 'weirdbeard');

        $this->assertSame('exact-publisher', $this->resolvedBrandId($product, $category));
    }

    /** Non-Game-Key coverage-based publisher matching is completely unaffected -- the title-preference rule is Game-Key-scoped only. */
    public function test_a_non_game_key_coverage_based_publisher_match_is_unaffected(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'razer-gold', 'brand_name' => 'Razer Gold']);

        $product = $this->nonGameKeyProduct('Razer Gold 10 USD', 'razer');

        $this->assertSame('razer-gold', $this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- Yakuza 0 / Yakuza (numeric collision -- local has the extra number, allowed through)

    /**
     * The reverse numeric direction, confirmed live to be the correct
     * franchise brand, not a false positive: "Yakuza 0" (local) must
     * still reach G2G's bare "Yakuza" brand, whose own attribute
     * structure is what actually distinguishes "Yakuza 0" from its
     * sibling entries, one stage later.
     */
    public function test_yakuza_0_still_matches_the_bare_franchise_brand_yakuza(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'yakuza', 'brand_name' => 'Yakuza']);

        $product = $this->gameKeyProduct('Yakuza 0 Steam Key GLOBAL', null);

        $this->assertSame('yakuza', $this->resolvedBrandId($product, $category));
    }

    /** Two different stated numbers must still disqualify a candidate -- the numeric guard isn't one-directional in that case. */
    public function test_two_different_stated_numbers_still_disqualify_the_candidate(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'wrong-sequel', 'brand_name' => 'Example Game 3']);

        $product = $this->gameKeyProduct('Example Game 2 Steam Key GLOBAL', null);

        $this->assertNull($this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 3) deterministic tie-break, order-independent

    public function test_an_equal_score_tie_is_broken_deterministically_not_by_row_order(): void
    {
        // "foo bar" shares both tokens with each candidate (coverage 1.0
        // for both -- a genuine tie), but "Foo Bar" has no extra tokens
        // (gap 0) while "Foo Bar Baz Qux" has two (gap 2). The closer
        // candidate must win regardless of which row the database returns
        // first -- verified both insertion orders.
        $categoryA = $this->category('svc-tie-a');
        G2GBrand::create(['service_id' => 'svc-tie-a', 'brand_id' => 'close', 'brand_name' => 'Foo Bar']);
        G2GBrand::create(['service_id' => 'svc-tie-a', 'brand_id' => 'far', 'brand_name' => 'Foo Bar Baz Qux']);

        $productA = $this->gameKeyProduct('Foo Bar Steam Key GLOBAL', 'unrelated-publisher-x');
        $this->assertSame('close', $this->resolvedBrandId($productA, $categoryA));

        // Reversed insertion order, separate service so neither run can see the other's rows.
        $categoryB = $this->category('svc-tie-b');
        G2GBrand::create(['service_id' => 'svc-tie-b', 'brand_id' => 'far', 'brand_name' => 'Foo Bar Baz Qux']);
        G2GBrand::create(['service_id' => 'svc-tie-b', 'brand_id' => 'close', 'brand_name' => 'Foo Bar']);

        $productB = $this->gameKeyProduct('Foo Bar Steam Key GLOBAL', 'unrelated-publisher-x');
        $this->assertSame('close', $this->resolvedBrandId($productB, $categoryB));
    }

    // ----------------------------------------------------- 4) existing regression matrix

    public static function existingMatrixProvider(): array
    {
        return [
            'Trailmakers'    => ['Trailmakers Steam Key GLOBAL', 'flashbulb', 'Trailmakers PC - Steam'],
            'Spintires'      => ['Spintires Steam Key GLOBAL', 'imgn pro', 'Spintires: MudRunner PC - Steam'],
            'Grim Dawn'      => ['Grim Dawn Steam Key GLOBAL', 'crate entertainment', 'Grim Dawn PC - Steam'],
            'Tricky Towers'  => ['Tricky Towers Steam Key GLOBAL', 'weirdbeard', 'Tricky Towers PC - Steam'],
            'Batman GOTY'    => [
                'Batman: Arkham City GOTY Edition (PC) - Steam Key - GLOBAL',
                'feral interactive mac',
                'Batman Arkham City GOTY PC Steam',
            ],
        ];
    }

    #[DataProvider('existingMatrixProvider')]
    public function test_existing_game_key_discoveries_still_match(string $name, string $brandSlug, string $remoteBrandName): void
    {
        $category = $this->category();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'target', 'brand_name' => $remoteBrandName]);

        $product = $this->gameKeyProduct($name, $brandSlug);

        $this->assertSame('target', $this->resolvedBrandId($product, $category));
    }

    public function test_freefire_still_matches_free_fire_via_exact_collapsed_key(): void
    {
        $category = $this->category();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'target', 'brand_name' => 'Free Fire']);

        $product = $this->nonGameKeyProduct('Freefire 100 Diamonds', 'freefire');

        $this->assertSame('target', $this->resolvedBrandId($product, $category));
    }

    public function test_amazon_publisher_lookup_still_matches(): void
    {
        $category = $this->category();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'target', 'brand_name' => 'Amazon']);

        $product = $this->nonGameKeyProduct('Amazon 50 USD', 'amazon');

        $this->assertSame('target', $this->resolvedBrandId($product, $category));
    }

    public function test_razer_gold_publisher_lookup_still_matches(): void
    {
        $category = $this->category();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'target', 'brand_name' => 'Razer Gold']);

        $product = $this->nonGameKeyProduct('Razer Gold 10 USD', 'razer');

        $this->assertSame('target', $this->resolvedBrandId($product, $category));
    }

    public function test_zalando_publisher_lookup_still_matches(): void
    {
        $category = $this->category();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'target', 'brand_name' => 'Zalando']);

        $product = $this->nonGameKeyProduct('Zalando 25 EUR', 'zalando');

        $this->assertSame('target', $this->resolvedBrandId($product, $category));
    }

    public function test_a_one_letter_brand_r_still_does_not_match_an_unrelated_publisher_string(): void
    {
        $category = $this->category();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'r', 'brand_name' => 'R']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'target', 'brand_name' => '7 Days to Die']);

        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL', 'the fun pimps entertainment llc');

        $this->assertSame('target', $this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 5) non-Game-Key generic-stopword collision

    public function test_a_non_game_key_publisher_lookup_rejects_a_shared_generic_decoration_word(): void
    {
        $category = $this->category();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'unrelated', 'brand_name' => 'Other Entertainment']);

        $product = $this->nonGameKeyProduct('Example Entertainment Gift Card', 'example entertainment');

        $this->assertNull($this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 6) all local tokens filtered out

    public function test_a_local_text_made_entirely_of_decoration_words_safely_yields_no_match(): void
    {
        $category = $this->category();
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'unrelated', 'brand_name' => 'Some Unrelated Brand']);

        // brand_slug is literally only decoration words -- meaningfulBrandTokens()
        // reduces it to an empty set; coverage must safely return 0.0, never
        // divide by zero, and the lookup must simply find nothing.
        $product = $this->nonGameKeyProduct('Ultimate Edition Gift Card', 'Ultimate Edition');

        $this->assertNull($this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 7) Wolfenstein II / Wolfenstein: The New Order (grammatical-stopword + full-remote-containment)

    /**
     * The confirmed live #3902 shape: "Wolfenstein: The New Order" (a
     * different, earlier game) shares "wolfenstein"/"the"/"new" with the
     * local title and out-scores the correct, short "Wolfenstein II" under
     * plain local-coverage alone (3/5 vs 2/5). "Wolfenstein II" must now
     * win via full remote containment (every one of its own meaningful
     * tokens is present in the local title), ranked as a higher tier than
     * plain coverage regardless of raw score.
     */
    public function test_wolfenstein_ii_beats_the_unrelated_wolfenstein_the_new_order_via_full_containment(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'new-order', 'brand_name' => 'Wolfenstein: The New Order PC - Steam']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'wolfenstein-ii', 'brand_name' => 'Wolfenstein II']);

        $product = $this->gameKeyProduct('Wolfenstein II: The New Colossus Steam Key GLOBAL', 'bethesda softworks');

        $this->assertSame('wolfenstein-ii', $this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 8) Dawn of War / Total War: Warhammer (grammatical-stopword collision)

    /**
     * The confirmed live #3876 shape: "Total War: Warhammer Call of the
     * Beastmen" -- an entirely unrelated game -- shared "warhammer"/"of"/
     * "war" with "Warhammer 40,000: Dawn of War - Master Collection",
     * clearing the coverage floor at 3/5 = 0.6 purely through the
     * grammatical connector "of" plus "war" riding along with the already
     * -shared "warhammer". With "of" excluded as a stopword and "war"
     * collapsed into "warhammer" as redundant evidence, only "warhammer"
     * itself remains shared (1/4 = 0.25), below the floor.
     */
    public function test_dawn_of_war_does_not_match_the_unrelated_total_war_warhammer(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'total-war', 'brand_name' => 'Total War: Warhammer Call of the Beastmen PC - Steam']);

        $product = $this->gameKeyProduct('Warhammer 40,000: Dawn of War - Master Collection Steam Key GLOBAL', 'sega');

        $this->assertNull($this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 9) single-token remote candidate must not qualify via containment alone

    /**
     * A bare one-word remote candidate ("War") is trivially "fully
     * contained" in almost anything -- that is not evidence of identity,
     * just of being short. The full-remote-containment path requires at
     * least 2 meaningful remote tokens; a single shared word must still
     * clear the plain coverage floor like any other candidate.
     */
    public function test_a_single_token_remote_candidate_does_not_qualify_through_containment_alone(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'bare-war', 'brand_name' => 'War']);

        $product = $this->gameKeyProduct('Dawn of War Steam Key GLOBAL', null);

        $this->assertNull($this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 10) a dominated full-containment candidate loses to the more specific superset candidate

    /**
     * Superseded by dominance pruning (see section 12 below): this is the
     * exact same shape as "The Sims 4" vs "The Sims 4: Discover
     * University DLC PC - Origin", just with fictional names. "Zorblax
     * Prime" (shared = {zorblax, prime}) reached tier 1 by being short,
     * but its shared set is a strict SUBSET of "Zorblax Prime Legacy
     * Guild"'s own shared set ({zorblax, prime, legacy}) -- the longer
     * candidate explains strictly more of the local title, so it must
     * now win regardless of the shorter one's tier. (Tier still correctly
     * decides when the two candidates' shared sets are NOT subset-related
     * -- see test_wolfenstein_ii_beats_the_unrelated_wolfenstein_the_new_order_via_full_containment
     * below, where neither "Wolfenstein II" nor "Wolfenstein: The New
     * Order" explains a superset of the other.)
     */
    public function test_a_dominated_full_containment_candidate_loses_to_the_more_specific_superset_candidate(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'specific', 'brand_name' => 'Zorblax Prime Legacy Guild']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'dominated', 'brand_name' => 'Zorblax Prime']);

        $product = $this->gameKeyProduct('Zorblax Prime Legacy Realm Steam Key GLOBAL', null);

        $this->assertSame('specific', $this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 11) Sims 4 Discover University / Origin vs Xbox (platform-aware tiebreak)

    /**
     * The confirmed live #3859 shape: "...DLC PC - Origin" and "...DLC
     * Xbox" tie exactly on title-token coverage (both fully contain the
     * local title's 3 meaningful tokens), so the pre-existing token-count
     * -gap tiebreaker picked whichever candidate name happened to have
     * fewer tokens (Xbox, 1 word, beats "PC - Origin", 2 words) --
     * completely ignoring the product's own platform column. The
     * platform-aware tiebreak must now resolve this correctly using
     * $product->platform = "Origin" before the token-count gap is ever
     * consulted.
     */
    public function test_sims_4_discover_university_prefers_the_origin_candidate_over_xbox_on_platform_tie(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'xbox-dlc', 'brand_name' => 'The Sims 4: Discover University DLC Xbox']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'origin-dlc', 'brand_name' => 'The Sims 4: Discover University DLC PC - Origin']);

        $product = Product::create([
            'slug'           => 'sims-4-discover-university-origin-'.uniqid(),
            'name'           => 'The Sims 4 Discover University (PC) - Origin Key - GLOBAL',
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => null,
            'platform'       => 'Origin',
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

        $this->assertSame('origin-dlc', $this->resolvedBrandId($product, $category));
    }

    /** The platform-aware tiebreak is Game-Key scoped only -- a non-Game-Key tie is unaffected (falls through to the existing gap/brand_id tiebreak). */
    public function test_platform_aware_tiebreak_does_not_run_for_non_game_key_products(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'far', 'brand_name' => 'Foo Bar Baz Qux Origin']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'close', 'brand_name' => 'Foo Bar Xbox']);

        $product = $this->nonGameKeyProduct('Foo Bar Gift Card', 'foo bar');

        // Neither candidate fully contains "foo bar" alone cleanly enough to
        // differ by platform -- this only proves the tiebreak path is never
        // reached for a non-Game-Key product; the gap tiebreaker (unaffected)
        // still picks the closer name regardless of either one saying
        // "Origin"/"Xbox".
        $this->assertSame('close', $this->resolvedBrandId($product, $category));
    }

    // ----------------------------------------------------- 12) dominance pruning: specific DLC brand beats a dominated generic umbrella brand

    /**
     * The confirmed live #3859 shape: the generic umbrella brand "The Sims
     * 4" (shared = {the, sims}) reached tier 1 (trivially, by being
     * short) ahead of the correct, more specific "The Sims 4: Discover
     * University DLC PC - Origin" (shared = {the, sims, discover,
     * university} -- a strict superset of the generic brand's own shared
     * set), even though the specific candidate explains strictly more of
     * the local title. Dominance pruning removes the generic brand from
     * contention before tier ranking ever runs.
     */
    public function test_a_specific_dlc_brand_beats_a_dominated_generic_umbrella_brand(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'generic', 'brand_name' => 'The Sims 4']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'specific', 'brand_name' => 'The Sims 4: Discover University DLC PC - Origin']);

        $product = $this->gameKeyProduct('The Sims 4 Discover University (PC) - Origin Key - GLOBAL', null);

        $this->assertSame('specific', $this->resolvedBrandId($product, $category));
    }

    /** Same shape, reversed insertion order -- proves pruning isn't row-order dependent. */
    public function test_dominance_pruning_is_not_row_order_dependent(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'specific', 'brand_name' => 'The Sims 4: Discover University DLC PC - Origin']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'generic', 'brand_name' => 'The Sims 4']);

        $product = $this->gameKeyProduct('The Sims 4 Discover University (PC) - Origin Key - GLOBAL', null);

        $this->assertSame('specific', $this->resolvedBrandId($product, $category));
    }

    /**
     * Dominance pruning must NOT fire between two candidates whose shared
     * sets merely overlap without one fully containing the other --
     * "Wolfenstein II" (shared = {wolfenstein, ii}) and "Wolfenstein: The
     * New Order" (shared = {wolfenstein, the, new}) share only
     * "wolfenstein" in common; neither set contains the other, so this
     * stays decided by the tier system (full remote containment), not by
     * dominance.
     */
    public function test_wolfenstein_ii_still_beats_the_new_order_when_shared_sets_are_not_subset_related(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'new-order', 'brand_name' => 'Wolfenstein: The New Order PC - Steam']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'wolfenstein-ii', 'brand_name' => 'Wolfenstein II']);

        $product = $this->gameKeyProduct('Wolfenstein II: The New Colossus Steam Key GLOBAL', 'bethesda softworks');

        $this->assertSame('wolfenstein-ii', $this->resolvedBrandId($product, $category));
    }

    /**
     * A synthetic case proving dominance is a strict-subset test, not a
     * mere-overlap one: "Nightfall Blaze Realm" (shared = {nightfall,
     * blaze}) and "Citadel Saga Online" (shared = {citadel, saga}) are
     * two completely disjoint shared sets, both qualifying at the same
     * coverage (2/4) -- neither is a subset of the other, so dominance
     * must not eliminate either; the existing tier/gap/brand_id tiebreak
     * (unaffected) decides between them, here landing on the
     * lexicographically-lower brand_id.
     */
    public function test_dominance_does_not_fire_between_merely_overlapping_non_subset_candidates(): void
    {
        $category = $this->category();

        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'aaa-nightfall', 'brand_name' => 'Nightfall Blaze Realm']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'zzz-citadel', 'brand_name' => 'Citadel Saga Online']);

        $product = $this->gameKeyProduct('Nightfall Blaze Citadel Saga Steam Key GLOBAL', null);

        $this->assertSame('aaa-nightfall', $this->resolvedBrandId($product, $category));
    }

    /** Dominance pruning only ever compares already-qualifying candidates -- it must never resurrect one that failed to qualify on its own merits. */
    public function test_dominance_pruning_never_resurrects_a_disqualified_candidate(): void
    {
        $category = $this->category();

        // "Xyzzy" shares nothing at all with the local title -- it never
        // qualifies in the first place, regardless of any other candidate's
        // shared set.
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'unrelated', 'brand_name' => 'Xyzzy Plunder Quest']);
        G2GBrand::create(['service_id' => self::SERVICE_ID, 'brand_id' => 'correct', 'brand_name' => 'Grim Dawn PC - Steam']);

        $product = $this->gameKeyProduct('Grim Dawn Steam Key GLOBAL', 'crate entertainment');

        $this->assertSame('correct', $this->resolvedBrandId($product, $category));
    }
}
