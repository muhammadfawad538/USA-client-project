<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GProduct;
use App\Models\Product;
use App\Services\Exceptions\AttributeUnresolvedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A required "..._Deno" group sometimes splits into exactly two options,
 * "Base Game" and a DLC/expansion-labeled sibling (G2G's real
 * "Euro Truck Simulator 2_Platform_Deno": "Base Game" | "Downloadable
 * Content") -- neither option states a number, currency, brand, or
 * platform token, so scoreAttributeName() scored both zero and the job
 * refused regardless of how clear the answer actually was from our own
 * product's title.
 *
 * selectGameKeyBaseGameOrDlcVariant() reads what the local title states
 * BEYOND the brand it already matched (read off the same cached
 * G2GProduct row the numeric-suppression rule already reads) -- nothing
 * left over means the plain base game ("Euro Truck Simulator 2 Steam Key
 * GLOBAL"), something left over ("Euro Truck Simulator 2 - Scandinavia")
 * means some kind of variant. It only ever engages when the sibling is
 * explicitly labeled with G2G's own closed DLC vocabulary
 * (GAME_KEY_DLC_VARIANT_TERMS) -- "7 Days to Die - Key" is the exact same
 * two-option shape but states no edition/DLC meaning at all, and an
 * already-approved test (GameKeyNumericDenominationFalsePositiveTest)
 * requires that case to keep refusing, which this rule must not disturb.
 */
class GameKeyBaseGameOrDlcVariantSelectionTest extends TestCase
{
    use RefreshDatabase;

    private const G2G_PRODUCT_ID = 'g2g-product-1';

    private function gameKeyProduct(string $name): Product
    {
        return Product::create([
            'slug'           => str($name)->slug()->value(),
            'name'           => $name,
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => 'scs software',
            'platform'       => 'Steam',
            'region_code'    => 'GLOBAL',
        ]);
    }

    /** Simulates the G2GProduct cache row lookupG2GProductId() writes earlier in a real run. */
    private function seedMatchedBrand(string $matchedBrandText): void
    {
        G2GProduct::create([
            'product_id'   => self::G2G_PRODUCT_ID,
            'service_id'   => 'svc-test',
            'brand_id'     => 'brand-test',
            'product_name' => $matchedBrandText,
        ]);
    }

    /** @param array<int, string> $options */
    private function group(string $name, array $options): array
    {
        return [
            'attribute_group_id'   => 'grp-'.str($name)->slug(),
            'attribute_group_name' => $name,
            'is_required'          => 1,
            'attribute_list'       => array_map(fn ($o, $i) => [
                'attribute_id'   => 'attr-'.$i.'-'.str($o)->slug(),
                'attribute_name' => $o,
            ], $options, array_keys($options)),
        ];
    }

    private function build(Product $product, array $groups): array
    {
        $job = new SyncProductToG2GJob($product);

        $method = new \ReflectionMethod($job, 'buildAndStoreOfferAttributes');

        return $method->invoke(
            $job,
            ['payload' => ['attribute_group_list' => $groups]],
            self::G2G_PRODUCT_ID,
            $product,
            null
        );
    }

    /** The confirmed live #3816 shape: no leftover title text beyond the matched brand -- "Base Game" is correct. */
    public function test_a_plain_title_with_no_leftover_text_selects_base_game(): void
    {
        $this->seedMatchedBrand('Gift Cards > Euro Truck Simulator 2 > Global');
        $product = $this->gameKeyProduct('Euro Truck Simulator 2 Steam Key GLOBAL');

        $attributes = $this->build($product, [
            $this->group('Euro Truck Simulator 2_Platform_Deno', ['Base Game', 'Downloadable Content']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('base-game', $attributes[0]['attribute_id']);
    }

    /** The confirmed live #3975 shape: "scandinavia" is left over beyond the matched brand -- the DLC-labeled sibling is correct. */
    public function test_a_title_with_leftover_text_selects_the_dlc_labeled_sibling(): void
    {
        $this->seedMatchedBrand('Gift Cards > Euro Truck Simulator 2 > Global');
        $product = $this->gameKeyProduct('Euro Truck Simulator 2 - Scandinavia Steam Key GLOBAL');

        $attributes = $this->build($product, [
            $this->group('Euro Truck Simulator 2_Platform_Deno', ['Base Game', 'Downloadable Content']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('downloadable-content', $attributes[0]['attribute_id']);
    }

    /**
     * The exact live "7 Days to Die" shape this rule must NOT disturb: the
     * sole sibling restates the title verbatim, with no DLC/edition
     * meaning at all, so the rule must never engage, and the group stays
     * correctly refused exactly as before this change.
     */
    public function test_seven_days_to_die_regression_still_refuses(): void
    {
        $this->seedMatchedBrand('Gift Cards > 7 Days to Die > Global');
        $product = Product::create([
            'slug'           => '7-days-to-die-steam-key-global',
            'name'           => '7 Days to Die Steam Key GLOBAL',
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => 'the fun pimps entertainment llc',
            'platform'       => 'Steam',
            'region_code'    => 'GLOBAL',
        ]);

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [
            $this->group('7 Days to Die_Platform_Deno', ['Base Game', '7 Days to Die - Key']),
        ]);
    }

    /** Leftover text alone is not enough -- the sibling must also be labeled with G2G's own DLC vocabulary, or the rule stays silent. */
    public function test_leftover_text_present_but_sibling_not_dlc_vocabulary_still_refuses(): void
    {
        $this->seedMatchedBrand('Gift Cards > Euro Truck Simulator 2 > Global');
        $product = $this->gameKeyProduct('Euro Truck Simulator 2 - Scandinavia Steam Key GLOBAL');

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [
            $this->group('Euro Truck Simulator 2_Platform_Deno', ['Base Game', 'Euro Truck Simulator 2 - Key']),
        ]);
    }

    /** Three or more options is a different, stronger claim this rule does not make -- it must never guess among several named variants. */
    public function test_three_or_more_options_never_guesses_even_with_leftover_text(): void
    {
        $this->seedMatchedBrand('Gift Cards > Euro Truck Simulator 2 > Global');
        $product = $this->gameKeyProduct('Euro Truck Simulator 2 - Scandinavia Steam Key GLOBAL');

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [
            $this->group('Euro Truck Simulator 2_Platform_Deno', [
                'Base Game',
                'Euro Truck Simulator 2 - Scandinavia DLC',
                'Euro Truck Simulator 2 - Italia DLC',
            ]),
        ]);
    }

    /** A non-Game-Key product never computes a leftover-token set at all, so this rule can never engage for one. */
    public function test_a_non_game_key_product_never_engages_this_rule(): void
    {
        $product = Product::create([
            'slug'           => 'some-gift-card',
            'name'           => 'Some Gift Card 25 USD',
            'price_incl_vat' => 25.00,
            'price_currency' => 'usd',
        ]);

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [
            $this->group('Denomination', ['Base Game', 'Downloadable Content']),
        ]);
    }
}
