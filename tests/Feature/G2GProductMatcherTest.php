<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\G2GProductMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers the plan's Phase 2a Step 1: products must match correctly and consistently
 * across title, region, platform and key type.
 *
 * The names used here are taken from the production database, not invented, so the
 * cases reflect what the catalogs actually contain.
 */
class G2GProductMatcherTest extends TestCase
{
    use RefreshDatabase;

    private G2GProductMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new G2GProductMatcher();
    }

    private function product(string $name, ?string $brandSlug = null, ?string $currency = null, $faceValue = null, ?string $regionCode = null): Product
    {
        return new Product([
            'name'                => $name,
            'brand_slug'          => $brandSlug,
            'face_value_currency' => $currency,
            'face_value_amount'   => $faceValue,
            'region_code'         => $regionCode,
        ]);
    }

    private function candidate(string $name, string $id): array
    {
        return ['product_id' => $id, 'product_name' => $name];
    }

    // ---------------------------------------------------------------- parsing

    public function test_parses_local_name_into_brand_denomination_currency_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('paypal 15 GBP WW', 'paypal'));

        $this->assertSame('paypal', $parsed['brand']);
        $this->assertSame('GBP', $parsed['currency']);
        $this->assertSame('GLOBAL', $parsed['region']);
    }

    /**
     * The #4007 shape: brand_slug is null (a Keybin import), so the brand falls
     * back to whatever's left of the name after region/currency stripping --
     * "3DMark Steam Key GLOBAL" leaves "3DMark Steam Key". "Key" is dropped as
     * noise by normalizeBrand() already; "Steam" is a platform word, not part
     * of the brand, and left in would falsely agree with an unrelated "Steam
     * Wallet" listing. It must be dropped here too, leaving a bare "3dmark".
     */
    public function test_a_platform_word_is_not_folded_into_the_fallback_brand_when_brand_slug_is_missing(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('3DMark Steam Key GLOBAL', null));

        $this->assertSame('3dmark', $parsed['brand']);
        $this->assertSame('STEAM', $parsed['platform'], 'the platform must still be read from the full name, unaffected by the brand fix');
    }

    /** A name that is only a platform word must not be parsed to an empty brand -- falls back to the unfiltered tokens rather than losing the brand entirely. */
    public function test_a_name_that_is_only_a_platform_word_keeps_it_as_the_brand(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Steam 10 USD', null));

        $this->assertSame('steam', $parsed['brand']);
    }

    /** brand_slug still wins outright when present, platform word or not -- unaffected by this fix. */
    public function test_a_valid_brand_slug_is_never_touched_by_platform_word_filtering(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Steam Wallet 10 USD', 'steam'));

        $this->assertSame('steam', $parsed['brand']);
    }

    public function test_parses_g2g_taxonomy_name(): void
    {
        $parsed = $this->matcher->parseG2GProductName('Gift Cards > Amazon > UK');

        $this->assertSame('amazon', $parsed['brand']);
        $this->assertSame('GB', $parsed['region'], 'UK must fold to the ISO code GB');
    }

    // ----------------------------------- remote platform decoration (live-verified)

    /**
     * G2G bakes its own platform decoration directly into the brand segment
     * ("Trailmakers PC - Steam"), which normalizeBrand() has no reason to
     * strip on its own -- "pc"/"steam" are not noise words. For a one- or
     * two-word local title this diluted the remote token count enough to
     * fail brandSimilarity()'s 50% overlap floor outright. Confirmed live
     * against the real G2G catalogue for all four cases below.
     */
    public function test_grim_dawn_remote_brand_strips_platform_decoration(): void
    {
        $parsed = $this->matcher->parseG2GProductName('Gift Cards > Grim Dawn PC - Steam > Global');

        $this->assertSame('grim dawn', $parsed['brand']);
        $this->assertSame('Grim Dawn PC - Steam', $parsed['brand_raw'], 'the diagnostic brand_raw value keeps the original, undecorated-removal text');
    }

    public function test_tricky_towers_remote_brand_strips_platform_decoration(): void
    {
        $parsed = $this->matcher->parseG2GProductName('Gift Cards > Tricky Towers PC - Steam > Global');

        $this->assertSame('tricky towers', $parsed['brand']);
    }

    /**
     * The exact live defect: before this fix, "trailmakers" (1 token) vs
     * the undecorated remote brand "trailmakers pc steam" (3 tokens) scored
     * 1/3 = 0.33, below the 0.5 overlap floor, and was rejected outright
     * even though it was the only, correct candidate.
     */
    public function test_trailmakers_remote_brand_strips_platform_decoration(): void
    {
        $parsed = $this->matcher->parseG2GProductName('Gift Cards > Trailmakers PC - Steam > Global');

        $this->assertSame('trailmakers', $parsed['brand']);
    }

    /** G2G's own subtitle ("MudRunner") is real signal and must survive -- only the platform words are stripped. */
    public function test_spintires_remote_brand_strips_only_platform_words_not_the_real_subtitle(): void
    {
        $parsed = $this->matcher->parseG2GProductName('Gift Cards > Spintires: MudRunner PC - Steam > Global');

        $this->assertSame('spintires mudrunner', $parsed['brand']);
    }

    /**
     * The false-positive protection isPlatformWord() already has must carry
     * over unaffected: "PCMark" is one token, not "PC" + "Mark", so it must
     * never be stripped as a platform word on the remote side either.
     */
    public function test_pcmark_is_not_stripped_as_a_platform_word_on_the_remote_side(): void
    {
        $parsed = $this->matcher->parseG2GProductName('Gift Cards > 3DMark + PCMark 10 + VRMark - Key > Global');

        $this->assertStringContainsString('pcmark', $parsed['brand']);
    }

    /**
     * End-to-end proof, not just the parsed token: the real match() path
     * now confidently resolves Trailmakers against its only live candidate,
     * which was rejected before this fix.
     */
    public function test_trailmakers_matches_confidently_end_to_end(): void
    {
        $product = $this->product('Trailmakers Steam Key GLOBAL', 'flashbulb', null, null, 'GLOBAL');
        $product->store_category = 'game_keys';
        $product->platform = 'Steam';

        $result = $this->matcher->match($product, [
            $this->candidate('Gift Cards > Trailmakers PC - Steam > Global', 'g2g-trailmakers'),
        ]);

        $this->assertTrue($result['confident'], $result['reason']);
        $this->assertSame('g2g-trailmakers', $result['product']['product_id'] ?? null);
    }

    /** Same end-to-end proof for Spintires, whose remote brand also carries a real subtitle alongside the platform decoration. */
    public function test_spintires_matches_confidently_end_to_end(): void
    {
        $product = $this->product('Spintires Steam Key GLOBAL', 'imgn pro', null, null, 'GLOBAL');
        $product->store_category = 'game_keys';
        $product->platform = 'Steam';

        $result = $this->matcher->match($product, [
            $this->candidate('Gift Cards > Spintires: MudRunner PC - Steam > Global', 'g2g-spintires'),
        ]);

        $this->assertTrue($result['confident'], $result['reason']);
        $this->assertSame('g2g-spintires', $result['product']['product_id'] ?? null);
    }

    /**
     * The trailing token of a local name is not always a region — it is often a
     * currency. Treating "EUR" as a region would reject every valid candidate.
     * With nothing else to go on (no region_code on this fixture either), region
     * falls all the way through to the GLOBAL default rather than staying null.
     */
    public function test_trailing_currency_is_not_mistaken_for_a_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Rewarble Luxon Pay Variable EUR', 'rewarble-luxon-pay'));

        $this->assertSame('EUR', $parsed['currency']);
        $this->assertSame('GLOBAL', $parsed['region'], 'EUR is a currency, not a region, so it must not have been read as one');
    }

    public function test_ww_and_global_normalize_to_the_same_region(): void
    {
        $this->assertSame(
            $this->matcher->normalizeRegion('WW'),
            $this->matcher->normalizeRegion('Global')
        );
    }

    public function test_brand_normalization_strips_punctuation_and_noise_words(): void
    {
        $this->assertSame('rewarble dana', $this->matcher->normalizeBrand('Rewarble-DANA'));
        $this->assertSame('rewarble dana', $this->matcher->normalizeBrand('Rewarble DANA Gift Card'));
        $this->assertSame('amazon', $this->matcher->normalizeBrand('Amazon Gift Cards'));
    }

    // --------------------------------------------------- domain-style regions

    /**
     * Some suppliers fold the region into the product name as a domain-style
     * suffix ("Amazon.com.tr") instead of a separate trailing token ("amazon TR").
     * This must parse generically off any ccTLD, not a list of specific brands or
     * suffixes -- these cases were product #1668 ("Amazon.com.tr 100 TRY"), which
     * used to fail with region null and a false "ambiguous" tie between two
     * unrelated regions because the ".tr" was silently dropped rather than read.
     */
    public function test_single_label_cctld_suffix_is_read_as_a_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Razer.de 20 EUR', 'razer'));

        $this->assertSame('DE', $parsed['region']);
        $this->assertSame('razer', $parsed['brand']);
    }

    public function test_two_label_cctld_suffix_is_read_as_a_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Amazon.com.tr 100 TRY', 'amazon'));

        $this->assertSame('TR', $parsed['region']);
        $this->assertSame('TRY', $parsed['currency']);
        $this->assertSame('amazon', $parsed['brand']);
    }

    public function test_co_dot_cctld_suffix_folds_to_the_same_iso_code_as_the_standalone_alias(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Apple.co.uk 50 GBP', 'apple'));

        $this->assertSame('GB', $parsed['region'], 'co.uk must fold to GB the same as a standalone "UK" token');
        $this->assertSame('apple', $parsed['brand']);
    }

    public function test_com_dot_cctld_suffix_is_read_as_a_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Google.com.au 25 AUD', 'google'));

        $this->assertSame('AU', $parsed['region']);
        $this->assertSame('google', $parsed['brand']);
    }

    /** A domain-derived region must reject a mismatched candidate exactly like a standalone one does. */
    public function test_domain_derived_region_is_used_to_reject_a_wrong_region_candidate(): void
    {
        $result = $this->matcher->match(
            $this->product('Amazon.com.tr 100 TRY', 'amazon'),
            [$this->candidate('Gift Cards > Amazon > UK', 'amazon-uk')]
        );

        $this->assertNull($result['product'], 'A UK product must never satisfy a TR order');
    }

    /** And it must let a matching region through, same as a standalone one. */
    public function test_domain_derived_region_matches_the_corresponding_candidate(): void
    {
        $result = $this->matcher->match(
            $this->product('Amazon.com.tr 100 TRY', 'amazon'),
            [
                $this->candidate('Gift Cards > Amazon > UK', 'amazon-uk'),
                $this->candidate('Gift Cards > Amazon > TR', 'amazon-tr'),
            ]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('amazon-tr', $result['product']['product_id']);
    }

    /**
     * This is the actual failure #1668 hit: two candidates from different regions
     * used to score identically because the region signal was silently lost, so
     * the matcher declared them "ambiguous" instead of correctly finding neither
     * one acceptable. With the region read off the domain suffix, both are now
     * rejected outright rather than treated as a coin flip.
     */
    public function test_domain_derived_region_prevents_the_false_ambiguous_tie(): void
    {
        $result = $this->matcher->match(
            $this->product('Amazon.com.tr 100 TRY', 'amazon'),
            [
                $this->candidate('Gift Cards > Amazon > UK', 'amazon-uk'),
                $this->candidate('Gift Cards > Amazon > AT', 'amazon-at'),
            ]
        );

        $this->assertNull($result['product']);
        $this->assertStringNotContainsString('Ambiguous', $result['reason']);
    }

    /** A generic top-level domain label alone ("brand.com") is not a country and must not be read as one. */
    public function test_generic_dot_com_suffix_is_not_mistaken_for_a_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('Steam.com 20 USD WW', 'steam'));

        $this->assertSame('GLOBAL', $parsed['region'], 'the region must still come from the standalone WW token');
        $this->assertSame('steam', $parsed['brand']);
    }

    /** A plain decimal token must not be mistaken for a domain suffix and read as a region. */
    public function test_decimal_denomination_is_not_mistaken_for_a_domain_region(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('razer 9.99 EUR WW', 'razer'));

        $this->assertSame('GLOBAL', $parsed['region']);
        $this->assertSame('EUR', $parsed['currency']);
    }

    /** Existing space-separated region parsing must be unaffected by the new domain path. */
    public function test_standalone_region_token_still_parses_after_the_domain_change(): void
    {
        $parsed = $this->matcher->parseLocalProduct($this->product('paypal 15 GBP WW', 'paypal'));

        $this->assertSame('GLOBAL', $parsed['region']);
        $this->assertSame('GBP', $parsed['currency']);
    }

    // ---------------------------------------------------------------- matching

    public function test_matches_brand_and_region(): void
    {
        $result = $this->matcher->match(
            $this->product('amazon 50 GBP UK', 'amazon'),
            [
                $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
                $this->candidate('Gift Cards > Amazon > UK', 'amazon-uk'),
            ]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('amazon-uk', $result['product']['product_id']);
    }

    /**
     * The failure that motivated this work: a buyer paying for one region must never
     * be handed another region's code.
     */
    public function test_wrong_region_candidate_is_rejected_outright(): void
    {
        $result = $this->matcher->match(
            $this->product('amazon 50 AUD AU', 'amazon'),
            [$this->candidate('Gift Cards > Amazon > UK', 'amazon-uk')]
        );

        $this->assertNull($result['product'], 'A UK product must never satisfy an AU order');
    }

    public function test_exact_region_is_preferred_over_global(): void
    {
        $result = $this->matcher->match(
            $this->product('amazon 50 GBP UK', 'amazon'),
            [
                $this->candidate('Gift Cards > Amazon > Global', 'amazon-global'),
                $this->candidate('Gift Cards > Amazon > UK', 'amazon-uk'),
            ]
        );

        $this->assertSame('amazon-uk', $result['product']['product_id']);
    }

    public function test_global_candidate_satisfies_a_regional_request(): void
    {
        $result = $this->matcher->match(
            $this->product('eneba 20 EUR DE', 'eneba'),
            [$this->candidate('Gift Cards > Eneba > Global', 'eneba-global')]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('eneba-global', $result['product']['product_id']);
    }

    // ------------------------------------------------- the old failure modes

    /**
     * The old matcher ended with `return $g2gProductList[0]`, so an unrelated
     * product was returned as a confident match whenever nothing matched.
     */
    public function test_unrelated_catalog_never_yields_a_match(): void
    {
        $result = $this->matcher->match(
            $this->product('paypal 5 AUD WW', 'paypal'),
            [
                $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
                $this->candidate('Gift Cards > Airbnb > NL', 'airbnb-nl'),
                $this->candidate('Gift Cards > Twitch > UK', 'twitch-uk'),
            ]
        );

        $this->assertNull($result['product'], 'No candidate is a paypal product');
        $this->assertStringContainsString('No candidate matched', $result['reason']);
    }

    /**
     * The old matcher took the first word and substring-matched it, so "Free Fire"
     * would latch onto any product name containing "free".
     */
    public function test_single_shared_word_is_not_enough_to_match(): void
    {
        $result = $this->matcher->match(
            $this->product('Free Fire 210 + 21 Diamonds', 'free-fire'),
            [$this->candidate('Gift Cards > Freenow Travel Credit > DE', 'freenow-de')]
        );

        $this->assertNull($result['product']);
    }

    /** Two equally plausible candidates are a coin flip; a human decides instead. */
    public function test_ambiguous_candidates_are_sent_for_review(): void
    {
        $result = $this->matcher->match(
            $this->product('razer 40 PLN EU', 'razer'),
            [
                $this->candidate('Gift Cards > Razer > Global', 'razer-a'),
                $this->candidate('Gift Cards > Razer Gift Card > Global', 'razer-b'),
            ]
        );

        $this->assertNull($result['product']);
        $this->assertStringContainsString('Ambiguous', $result['reason']);
    }

    public function test_empty_candidate_list_is_reported_not_guessed(): void
    {
        $result = $this->matcher->match($this->product('paypal 5 AUD WW', 'paypal'), []);

        $this->assertNull($result['product']);
        $this->assertSame(0.0, $result['score']);
    }

    // ---------------------------------------------------------------- platform

    public function test_conflicting_platforms_are_not_matched(): void
    {
        $result = $this->matcher->match(
            $this->product('Apex Legends Coin PlayStation 1000', 'apex-legends'),
            [$this->candidate('Gift Cards > Apex Legends Coin Xbox > Global', 'apex-xbox')]
        );

        $this->assertFalse($result['confident'], 'Xbox must not satisfy a PlayStation order');
    }

    public function test_platform_aliases_fold_together(): void
    {
        $this->assertSame('XBOX', $this->matcher->detectPlatform('Apex Legends Coin Xbox One'));
        $this->assertSame('XBOX', $this->matcher->detectPlatform('Apex Coin XB1'));
        $this->assertSame('PSN', $this->matcher->detectPlatform('PlayStation Network Card'));
    }

    /** Multi-word brands must survive hyphenation differences between catalogs. */
    public function test_multiword_hyphenated_brand_matches(): void
    {
        $result = $this->matcher->match(
            $this->product('rewarble-discord 50 USD WW', 'rewarble-discord'),
            [
                $this->candidate('Gift Cards > Rewarble Discord > Global', 'rw-discord'),
                $this->candidate('Gift Cards > Zalando > PL', 'zalando-pl'),
            ]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('rw-discord', $result['product']['product_id']);
    }

    // ------------------------------------------- brand-containment tightening

    /**
     * The #2771 failure: a single-word local brand ("steam") is not the same
     * thing as that word turning up buried inside a much longer, unrelated
     * brand name ("Langoth PC - Steam" — a specific game's Steam-platform
     * key, not a Steam gift card). The old full-containment rule scored this
     * 0.90 purely because every local token appeared somewhere in the
     * remote name; the overlap floor now applies before that bonus, so one
     * shared word out of three does not qualify.
     */
    public function test_steam_does_not_match_an_unrelated_product_that_merely_contains_the_word(): void
    {
        $result = $this->matcher->match(
            $this->product('steam 5 USD', 'steam'),
            [$this->candidate('Gift Cards > Langoth PC - Steam > Global', 'langoth-steam')]
        );

        $this->assertNull($result['product'], 'Langoth PC - Steam is not a Steam gift card');
    }

    /** The real product #2771 should have matched instead. */
    public function test_steam_matches_steam_wallet(): void
    {
        $result = $this->matcher->match(
            $this->product('steam 5 USD', 'steam'),
            [
                $this->candidate('Gift Cards > Langoth PC - Steam > Global', 'langoth-steam'),
                $this->candidate('Gift Cards > Steam Wallet > US', 'steam-wallet-us'),
            ]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('steam-wallet-us', $result['product']['product_id']);
    }

    /**
     * An exact (post-normalization) brand match is unaffected by the overlap
     * floor -- it is caught earlier, by the $local === $remote equality
     * check, never by the containment/overlap branch at all.
     */
    public function test_mobile_legends_matches_mobile_legends(): void
    {
        $result = $this->matcher->match(
            $this->product('Mobile Legends 56 Diamonds', 'mobile legends'),
            [$this->candidate('Top Up > Mobile Legends > Global', 'ml-topup')]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('ml-topup', $result['product']['product_id']);
    }

    /**
     * A one-word local brand fully contained in a two-word remote brand
     * (overlap 1/2 = 0.5, exactly at the floor) must still score the 0.90
     * containment bonus -- this is the legitimate shape the floor must not
     * break, not just the false positive it exists to reject.
     */
    public function test_razer_still_matches_razer_gold(): void
    {
        $result = $this->matcher->match(
            $this->product('razer 10 USD US', 'razer'),
            [$this->candidate('Gift Cards > Razer Gold > US', 'razer-gold-us')]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('razer-gold-us', $result['product']['product_id']);
    }

    /** Amazon's exact-brand fast path is unaffected. */
    public function test_amazon_still_matches_amazon(): void
    {
        $result = $this->matcher->match(
            $this->product('amazon 50 GBP UK', 'amazon'),
            [$this->candidate('Gift Cards > Amazon > UK', 'amazon-uk')]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('amazon-uk', $result['product']['product_id']);
    }

    // -------------------------------------------------------- region fallback

    /**
     * The #2771/#2093/#4530 shape: a worldwide product (no region in the name,
     * no region_code -- a supplier reports a country only when a card is locked
     * to one) must prefer a genuine "... > Global" candidate over a pile of
     * country-locked ones, not tie with them. Region now defaults to GLOBAL
     * instead of staying unset, so the existing exact-match region bonus in
     * score() can finally tell them apart.
     */
    public function test_global_product_selects_the_global_g2g_variant_over_country_variants(): void
    {
        $result = $this->matcher->match(
            $this->product('steam 5 USD', 'steam'),
            [
                $this->candidate('Gift Cards > Steam Wallet > IL', 'steam-il'),
                $this->candidate('Gift Cards > Steam Wallet > US', 'steam-us'),
                $this->candidate('Gift Cards > Steam Wallet > Global', 'steam-global'),
                $this->candidate('Gift Cards > Steam Wallet > BR', 'steam-br'),
            ]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('steam-global', $result['product']['product_id']);
    }

    /**
     * The #1945 (Google Play) shape: a worldwide product where G2G never lists
     * a Global variant at all, only country-locked ones. Every candidate ties
     * on brand alone even with the GLOBAL default applied -- correctly stays
     * unresolved rather than guessing a country's redemption code.
     */
    public function test_global_product_stays_ambiguous_when_no_global_variant_exists(): void
    {
        $result = $this->matcher->match(
            $this->product('google 10 USD', 'google'),
            [
                $this->candidate('Gift Cards > Google Play > MX', 'google-mx'),
                $this->candidate('Gift Cards > Google Play > SA', 'google-sa'),
            ]
        );

        $this->assertNull($result['product']);
        $this->assertStringContainsString('Ambiguous', $result['reason']);
    }

    /**
     * The name is checked before region_code, not just before the GLOBAL
     * default -- a product whose name states a country must win over a
     * region_code that disagrees with it (a stale or mismatched column value).
     */
    public function test_name_derived_region_overrides_region_code(): void
    {
        $parsed = $this->matcher->parseLocalProduct(
            $this->product('amazon 50 GBP UK', 'amazon', null, null, 'DE')
        );

        $this->assertSame('GB', $parsed['region'], 'The name says UK; the region_code column must not override it');
    }

    /**
     * The ordinary case the fallback exists for: no region in the name, but a
     * populated, correct region_code -- it must be read and normalized exactly
     * like a name-derived region would be, not just when nothing is available
     * at all.
     */
    public function test_region_code_is_used_when_the_name_states_no_region(): void
    {
        $result = $this->matcher->match(
            $this->product('razer 25 USD', 'razer', null, null, 'US'),
            [
                $this->candidate('Gift Cards > Razer Gold > US', 'razer-us'),
                $this->candidate('Gift Cards > Razer Gold > EU', 'razer-eu'),
            ]
        );

        $this->assertTrue($result['confident']);
        $this->assertSame('razer-us', $result['product']['product_id']);
    }

    /**
     * The GLOBAL default must not become a blanket "matches anything" --
     * an explicit, genuine region conflict elsewhere (platform, in this case)
     * still rejects, proving the fallback only supplies a missing region and
     * does not loosen any other check.
     */
    public function test_global_default_does_not_cause_an_incorrect_auto_match_on_an_unrelated_conflict(): void
    {
        $result = $this->matcher->match(
            $this->product('Apex Legends Coin PlayStation 1000', 'apex-legends'),
            [$this->candidate('Gift Cards > Apex Legends Coin Xbox > Global', 'apex-xbox')]
        );

        $this->assertFalse($result['confident'], 'A GLOBAL region default must not paper over a genuine platform conflict');
    }
}
