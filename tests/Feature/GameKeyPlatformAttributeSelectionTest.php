<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Services\Exceptions\AttributeUnresolvedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A required "...Platform..." attribute group (G2G's real shape, confirmed
 * live for product #3818: "7 Days to Die_Platform (Global)" offering
 * "PC - Steam" / "Playstation" / "Xbox") could never be resolved
 * automatically for a Game Key -- scoreAttributeName() only ever scored a
 * numeric match, a currency match, or the publisher brand_slug text, none
 * of which any of those three option names ever state. Every option
 * therefore scored zero and nothing was ever selected, regardless of the
 * product's own platform column already stating the right answer.
 *
 * Product.platform is now threaded through buildAndStoreOfferAttributes()
 * -> resolveAttributeGroup() -> selectAttribute() -> scoreAttributeName(),
 * gated strictly on store_category === GAME_KEYS, and matched by whole
 * token (normalizeGameKeyPlatformKey() / attributeNameHasPlatformToken()),
 * never by raw substring.
 */
class GameKeyPlatformAttributeSelectionTest extends TestCase
{
    use RefreshDatabase;

    private function gameKeyProduct(string $name, string $platform): Product
    {
        return Product::create([
            'slug'           => str($name)->slug()->value(),
            'name'           => $name,
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => 'the fun pimps entertainment llc',
            'platform'       => $platform,
            'region_code'    => 'GLOBAL',
        ]);
    }

    private function nonGameKeyProduct(string $name = 'Netflix 25 EUR EU'): Product
    {
        return Product::create([
            'slug'           => str($name)->slug()->value(),
            'name'           => $name,
            'price_incl_vat' => 25.00,
            'price_currency' => 'eur',
        ]);
    }

    /** @param array<int, string> $options */
    private function group(string $name, array $options, bool $required = true): array
    {
        return [
            'attribute_group_id'   => 'grp-'.str($name)->slug(),
            'attribute_group_name' => $name,
            'is_required'          => $required ? 1 : 0,
            'attribute_list'       => array_map(fn ($o, $i) => [
                'attribute_id'   => 'attr-'.$i.'-'.str($o)->slug(),
                'attribute_name' => $o,
            ], $options, array_keys($options)),
        ];
    }

    private function build(Product $product, array $groups, ?MarketplaceProductOverride $override = null): array
    {
        $job = new SyncProductToG2GJob($product);

        $method = new \ReflectionMethod($job, 'buildAndStoreOfferAttributes');

        return $method->invoke(
            $job,
            ['payload' => ['attribute_group_list' => $groups]],
            'g2g-product-1',
            $product,
            $override
        );
    }

    private function override(Product $product, array $locks): MarketplaceProductOverride
    {
        return MarketplaceProductOverride::create([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-product-1',
        ] + $locks);
    }

    /** The real shape found live for product #3818. */
    private function sevenDaysToDieGroup(): array
    {
        return $this->group('7 Days to Die_Platform (Global)', ['PC - Steam', 'Playstation', 'Xbox']);
    }

    public function test_steam_platform_resolves_pc_steam_automatically(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL', 'Steam');

        $attributes = $this->build($product, [$this->sevenDaysToDieGroup()]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('pc-steam', $attributes[0]['attribute_id']);
    }

    public function test_playstation_platform_resolves_playstation_automatically(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die PSN Key GLOBAL', 'PlayStation');

        $attributes = $this->build($product, [$this->sevenDaysToDieGroup()]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('playstation', $attributes[0]['attribute_id']);
    }

    public function test_xbox_platform_resolves_xbox_automatically(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Xbox Key GLOBAL', 'Xbox');

        $attributes = $this->build($product, [$this->sevenDaysToDieGroup()]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('xbox', $attributes[0]['attribute_id']);
    }

    /**
     * "SteamVR" must never be matched by a platform of "Steam" -- proves
     * the token match, not a raw substring test, is what's actually running.
     */
    public function test_platform_matching_is_by_whole_token_not_substring(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL', 'Steam');

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [
            $this->group('7 Days to Die_Platform (Global)', ['SteamVR Bundle', 'Playstation', 'Xbox']),
        ]);
    }

    /** A non-Game-Key product must behave exactly as before -- no platform signal reaches scoring at all. */
    public function test_a_non_game_key_product_gets_no_platform_signal_and_still_refuses_to_guess(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $this->build($this->nonGameKeyProduct(), [
            $this->group('Platform', ['PC - Steam', 'Playstation', 'Xbox']),
        ]);
    }

    /** A manual/locked platform override still wins over the automatic platform match. */
    public function test_a_locked_platform_override_still_wins_over_the_automatic_platform_match(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL', 'Steam');

        $attributes = $this->build(
            $product,
            [$this->sevenDaysToDieGroup()],
            $this->override($product, ['locked_platform' => 'xbox'])
        );

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('xbox', $attributes[0]['attribute_id']);
    }

    /**
     * Ambiguity protection is unaffected: an unknown/blank platform value
     * must still refuse rather than guess, exactly as before this fix.
     */
    public function test_a_game_key_with_no_platform_value_still_refuses_to_guess(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL', '');

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [$this->sevenDaysToDieGroup()]);
    }

    /**
     * The confirmed live #3801 shape: EA rebranded its PC storefront from
     * "Origin" to "EA App" industry-wide in 2024, but normalizeGameKeyPlatformKey()
     * had no case for it at all, so a product whose platform column still
     * reads "Origin" could never match G2G's now-renamed "PC - EA App"
     * option -- every option in "Titanfall 2_Platform (Global)" scored
     * zero and the job refused rather than guess.
     */
    public function test_origin_platform_resolves_pc_ea_app_automatically(): void
    {
        $product = $this->gameKeyProduct('Titanfall 2 Origin Key GLOBAL', 'Origin');

        $attributes = $this->build($product, [
            $this->group('Titanfall 2_Platform (Global)', ['PC - EA App', 'PC - Steam', 'PlayStation', 'Xbox']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('pc-ea-app', $attributes[0]['attribute_id']);
    }

    /**
     * A listing still spelled the old way ("Origin") must also resolve --
     * the alias accepts either term, since G2G's own catalogue may not have
     * every listing renamed yet.
     */
    public function test_origin_platform_also_resolves_a_listing_still_named_origin(): void
    {
        $product = $this->gameKeyProduct('Titanfall 2 Origin Key GLOBAL', 'Origin');

        $attributes = $this->build($product, [
            $this->group('Titanfall 2_Platform (Global)', ['PC - Origin', 'PC - Steam', 'PlayStation', 'Xbox']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('pc-origin', $attributes[0]['attribute_id']);
    }

    /** "EA App"/"Origin" must never be matched by an unrelated platform -- proves the alias is scoped, not a wildcard. */
    public function test_steam_platform_does_not_accidentally_match_an_ea_app_option(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL', 'Steam');

        $attributes = $this->build($product, [
            $this->group('7 Days to Die_Platform (Global)', ['PC - EA App', 'PC - Steam', 'Xbox']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('pc-steam', $attributes[0]['attribute_id']);
    }

    /**
     * The confirmed live #3846 shape, simplified: G2G sometimes states no
     * launcher at all, just bare "PC" -- previously this scored zero for
     * every platform key, since attributeNameHasPlatformToken() only ever
     * checked for the canonical key's own literal word ("steam"), never
     * the bare "pc" it was collapsed from.
     */
    public function test_bare_pc_resolves_automatically_for_steam_platform_with_no_launcher_stated(): void
    {
        $product = $this->gameKeyProduct('Elite Dangerous Steam Key GLOBAL', 'Steam');

        $attributes = $this->build($product, [
            $this->group('Elite Dangerous_Platform (Global)', ['PC', 'PlayStation', 'Xbox']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('pc', $attributes[0]['attribute_id']);
    }

    /**
     * The real, unresolved #3846 shape: both "PC" options state no
     * launcher, so the bare-PC fallback matches BOTH of them equally --
     * a genuine tie with no further signal, which must still refuse
     * rather than guess between "Live Server" and "Legacy Server".
     */
    public function test_two_bare_pc_options_with_no_other_signal_still_tie_and_refuse(): void
    {
        $product = $this->gameKeyProduct('Elite Dangerous Steam Key GLOBAL', 'Steam');

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [
            $this->group('Elite: Dangerous_Server', ['PC - Live Server', 'PC - Legacy Server', 'Xbox - Legacy Server']),
        ]);
    }

    /**
     * The critical safety property: a Steam-platform product must NEVER
     * match a bare-PC fallback against an option that states a SPECIFIC,
     * different launcher ("PC - EA App") just because both happen to say
     * "PC" -- the competing launcher word must disqualify the fallback.
     */
    public function test_steam_platform_does_not_match_a_pc_option_naming_a_different_launcher(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL', 'Steam');

        $attributes = $this->build($product, [
            $this->group('7 Days to Die_Platform (Global)', ['PC - EA App', 'PC - Steam', 'Xbox']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('pc-steam', $attributes[0]['attribute_id']);
    }

    /** Symmetric safety check: an Origin/EA-platform product must never match a bare-PC option naming Steam specifically. */
    public function test_origin_platform_does_not_match_a_pc_option_naming_steam(): void
    {
        $product = $this->gameKeyProduct('Titanfall 2 Origin Key GLOBAL', 'Origin');

        $attributes = $this->build($product, [
            $this->group('Titanfall 2_Platform (Global)', ['PC - Steam', 'PC - EA App', 'Xbox']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('pc-ea-app', $attributes[0]['attribute_id']);
    }
}
