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
}
