<?php

namespace Tests\Feature;

use App\Models\G2AProduct;
use App\Models\Product;
use App\Services\Marketplaces\Matching\G2AProductMatcher;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * G2AProductMatcher: matches a DigVault Product against a cached G2A
 * catalogue (g2a_products), confidently or not at all.
 *
 * A clean-room implementation -- not a refactor of G2GProductMatcher or
 * SyncProductToG2GJob's own brand-discovery methods, neither of which is
 * touched here. Every scenario below is the direct G2A-side analogue of an
 * already-confirmed-live G2G collision shape from earlier in this
 * engagement, re-verified against this independent implementation.
 *
 * Products and candidates are plain, unsaved model instances -- the
 * matcher only ever reads attributes already set on them, so no database
 * round-trip is needed to exercise the algorithm itself.
 */
class G2AProductMatcherTest extends TestCase
{
    private function product(array $attributes): Product
    {
        return new Product(array_merge([
            'store_category' => 'game_keys',
            'category'       => 'Game Key',
        ], $attributes));
    }

    private function candidate(string $productId, string $name, array $overrides = []): G2AProduct
    {
        return new G2AProduct(array_merge([
            'product_id' => $productId,
            'name'       => $name,
            'region'     => '',
            'platform'   => '',
            'publisher'  => '',
            'qty'        => 10,
        ], $overrides));
    }

    private function candidates(array $items): Collection
    {
        return collect($items);
    }

    // ----------------------------------------------------------------- 1) valid title/platform/region match

    public function test_a_clean_title_platform_and_region_match_is_confident(): void
    {
        $product = $this->product([
            'name'         => 'Grim Dawn Steam Key GLOBAL',
            'platform'     => 'Steam',
            'region_code'  => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Grim Dawn', ['platform' => 'Steam', 'region' => 'GLOBAL']),
        ]));

        $this->assertTrue($result['confident']);
        $this->assertSame('10000000000001', $result['product']['product_id']);
    }

    // ----------------------------------------------------------------- 2) platform mismatch

    public function test_a_platform_mismatch_excludes_the_candidate(): void
    {
        $product = $this->product([
            'name'        => 'Grim Dawn Xbox Key GLOBAL',
            'platform'    => 'Xbox',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Grim Dawn', ['platform' => 'Steam', 'region' => 'GLOBAL']),
        ]));

        $this->assertFalse($result['confident']);
        $this->assertNull($result['product']);
    }

    // ----------------------------------------------------------------- 3) region mismatch

    public function test_a_region_mismatch_excludes_the_candidate(): void
    {
        $product = $this->product([
            'name'        => 'Grim Dawn Steam Key US',
            'platform'    => 'Steam',
            'region_code' => 'US',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Grim Dawn', ['platform' => 'Steam', 'region' => 'EU']),
        ]));

        $this->assertFalse($result['confident']);
        $this->assertNull($result['product']);
    }

    /** GLOBAL on either side is universally compatible -- not a mismatch. */
    public function test_a_global_region_is_compatible_with_any_specific_region(): void
    {
        $product = $this->product([
            'name'        => 'Grim Dawn Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Grim Dawn', ['platform' => 'Steam', 'region' => 'EU']),
        ]));

        $this->assertTrue($result['confident']);
    }

    // ----------------------------------------------------------------- 4) numeric sequel/entry protection

    /** The confirmed Wreckfest shape: a bare local title must not match an unrelated, separately-sold sequel. */
    public function test_a_numeric_sequel_candidate_is_rejected_in_favour_of_the_bare_title(): void
    {
        $product = $this->product([
            'name'        => 'Wreckfest Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000002', 'Wreckfest 2'),
            $this->candidate('10000000000001', 'Wreckfest'),
        ]));

        $this->assertTrue($result['confident']);
        $this->assertSame('10000000000001', $result['product']['product_id']);
    }

    public function test_two_differently_numbered_candidates_both_reject_against_an_unmatching_local_number(): void
    {
        $product = $this->product([
            'name'        => 'Example Game 2 Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Example Game 3'),
        ]));

        $this->assertFalse($result['confident']);
        $this->assertNull($result['product']);
    }

    // ----------------------------------------------------------------- 5) dominance pruning

    /** The confirmed Sims 4 shape: a generic umbrella candidate must not beat a more specific one just by being short. */
    public function test_a_specific_candidate_beats_a_dominated_generic_umbrella_candidate(): void
    {
        $product = $this->product([
            'name'        => 'The Sims 4 Discover University Origin Key GLOBAL',
            'platform'    => 'Origin',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'The Sims 4'),
            $this->candidate('10000000000002', 'The Sims 4: Discover University DLC PC - Origin'),
        ]));

        $this->assertTrue($result['confident']);
        $this->assertSame('10000000000002', $result['product']['product_id']);
    }

    // ----------------------------------------------------------------- 6) ambiguous candidates

    /** Two genuinely, unbroken-tied candidates (disjoint shared tokens, neither dominates) must fail closed, not pick arbitrarily. */
    public function test_a_genuine_unbroken_tie_is_reported_as_ambiguous(): void
    {
        $product = $this->product([
            'name'        => 'Nightfall Blaze Citadel Saga Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Nightfall Blaze Realm'),
            $this->candidate('10000000000002', 'Citadel Saga Online'),
        ]));

        $this->assertFalse($result['confident']);
        $this->assertNull($result['product']);
        $this->assertStringContainsString('Ambiguous', $result['reason']);
        $this->assertNotNull($result['runner_up']);
    }

    // ----------------------------------------------------------------- 7) no candidate

    public function test_no_candidates_at_all_is_reported_cleanly(): void
    {
        $product = $this->product([
            'name'        => 'Grim Dawn Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([]));

        $this->assertFalse($result['confident']);
        $this->assertNull($result['product']);
        $this->assertNull($result['runner_up']);
    }

    public function test_candidates_sharing_nothing_with_the_local_title_yield_no_match(): void
    {
        $product = $this->product([
            'name'        => 'Grim Dawn Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Totally Unrelated Title'),
        ]));

        $this->assertFalse($result['confident']);
    }

    // ----------------------------------------------------------------- 8) publisher relevance

    /** G2A's own structured publisher field breaks an otherwise-exact tie between two identically-scoring candidates. */
    public function test_a_matching_publisher_breaks_an_otherwise_exact_tie(): void
    {
        $product = $this->product([
            'name'        => 'Mystic Realms Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
            'brand_slug'  => 'acme games',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000002', 'Mystic Realms', ['publisher' => 'Other Publisher']),
            $this->candidate('10000000000001', 'Mystic Realms', ['publisher' => 'Acme Games']),
        ]));

        $this->assertTrue($result['confident']);
        $this->assertSame('10000000000001', $result['product']['product_id']);
    }

    /** A sparse/blank publisher on either side is simply no signal -- never a reason to refuse an otherwise-good match. */
    public function test_a_blank_publisher_does_not_block_an_otherwise_confident_match(): void
    {
        $product = $this->product([
            'name'        => 'Grim Dawn Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
            'brand_slug'  => 'crate entertainment',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Grim Dawn', ['publisher' => '']),
        ]));

        $this->assertTrue($result['confident']);
    }

    // ----------------------------------------------------------------- generic-word / stopword safety (existing-regression shapes)

    /** The confirmed Dawn of War shape: a shared grammatical stopword ("of") plus a shared word already covered by another shared word ("war" inside "warhammer") must not be enough to pass. */
    public function test_a_generic_connector_word_collision_does_not_pass(): void
    {
        $product = $this->product([
            'name'        => 'Warhammer 40,000: Dawn of War - Master Collection Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Total War: Warhammer Call of the Beastmen'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /** The confirmed short-brand containment shape: a franchise word alone is not enough for a short local title. */
    public function test_a_short_local_title_requires_full_containment_not_a_partial_majority(): void
    {
        $product = $this->product([
            'name'        => 'Worms Revolution Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Worms Rumble'),
            $this->candidate('10000000000002', 'Worms Armageddon'),
        ]));

        $this->assertFalse($result['confident']);
    }

    // ----------------------------------------------------------------- 9) edition/variant compatibility (confirmed live false positives)

    /** Skyrim Legendary Edition must not confidently match Skyrim Special Edition -- different named editions. */
    public function test_a_legendary_edition_does_not_match_a_special_edition(): void
    {
        $product = $this->product([
            'name'        => 'The Elder Scrolls V: Skyrim Legendary Edition Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'The Elder Scrolls V: Skyrim Special Edition'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /** An unqualified base title must not confidently match a candidate stating a specific edition. */
    public function test_an_unqualified_base_title_does_not_match_a_named_special_edition(): void
    {
        $product = $this->product([
            'name'        => 'The Elder Scrolls V: Skyrim Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'The Elder Scrolls V: Skyrim Special Edition'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /** Middle-earth: Shadow of War Definitive Edition must not confidently match the Standard Edition. */
    public function test_a_definitive_edition_does_not_match_a_standard_edition(): void
    {
        $product = $this->product([
            'name'        => 'Middle-earth: Shadow of War Definitive Edition Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Middle-earth: Shadow of War Standard Edition'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /** Middle-earth: Shadow of War Definitive Edition must not confidently match the Day One Edition. */
    public function test_a_definitive_edition_does_not_match_a_day_one_edition(): void
    {
        $product = $this->product([
            'name'        => 'Middle-earth: Shadow of War Definitive Edition Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Middle-earth: Shadow of War Day One Edition'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /** Batman: Arkham Origins (base) must not confidently match its own Season Pass. */
    public function test_a_base_title_does_not_match_its_own_season_pass(): void
    {
        $product = $this->product([
            'name'        => 'Batman: Arkham Origins Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Batman: Arkham Origins Season Pass'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /** Euro Truck Simulator 2 Gold Edition must not confidently match the bare base game. */
    public function test_a_gold_edition_does_not_match_the_bare_base_game(): void
    {
        $product = $this->product([
            'name'        => 'Euro Truck Simulator 2 Gold Edition Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Euro Truck Simulator 2'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /** Batman: Arkham Knight (base) must not confidently match its own Premium Edition. */
    public function test_a_base_title_does_not_match_its_own_premium_edition(): void
    {
        $product = $this->product([
            'name'        => 'Batman: Arkham Knight Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Batman: Arkham Knight Premium Edition'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /**
     * The confirmed Euro Truck Simulator 2 "Scandinavia" shape: a map-DLC
     * name has no generic edition-qualifier word at all (so the qualifier
     * gate above lets it through unchanged), yet it is still a genuine,
     * unexplained leftover local token the base game candidate never
     * states -- caught instead by the raw local-token containment check.
     */
    public function test_a_named_dlc_without_a_generic_qualifier_word_still_fails_closed(): void
    {
        $product = $this->product([
            'name'        => 'Euro Truck Simulator 2 - Scandinavia Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Euro Truck Simulator 2'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /**
     * The confirmed Pillars of Eternity II "Obsidian Edition" shape: a
     * developer-name-based edition label is not a recognisable generic
     * qualifier word either, so it too is only caught by raw local-token
     * containment, not the qualifier gate.
     */
    public function test_a_developer_named_edition_without_a_generic_qualifier_word_still_fails_closed(): void
    {
        $product = $this->product([
            'name'        => 'Pillars of Eternity II: Deadfire Obsidian Edition Steam Key GLOBAL',
            'platform'    => 'Steam',
            'region_code' => 'GLOBAL',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Pillars of Eternity II: Deadfire'),
        ]));

        $this->assertFalse($result['confident']);
    }

    /**
     * Non-regression: the confirmed Total War: WARHAMMER II shape. The
     * substring-collapse inside sharedTokens() drops "war" because it rides
     * along with the already-shared "warhammer", scoring only 0.75 even
     * though every local token is genuinely present in the candidate --
     * raw local-token containment (plain array_diff, not the dedup'd shared
     * set) must still recognise this as fully explained and confident.
     */
    public function test_a_substring_collapsed_score_is_still_confident_when_every_local_token_is_literally_present(): void
    {
        $product = $this->product([
            'name'        => 'Total War: WARHAMMER II Steam Key EUROPE',
            'platform'    => 'Steam',
            'region_code' => 'EU',
        ]);

        $result = (new G2AProductMatcher())->match($product, $this->candidates([
            $this->candidate('10000000000001', 'Total War: WARHAMMER II', ['platform' => 'Steam', 'region' => 'EU']),
        ]));

        $this->assertTrue($result['confident']);
        $this->assertSame('10000000000001', $result['product']['product_id']);
    }
}
