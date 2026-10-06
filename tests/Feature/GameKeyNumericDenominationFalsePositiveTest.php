<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\Product;
use App\Services\CurrencyConverter;
use App\Services\Exceptions\AttributeUnresolvedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * buildAndStoreOfferAttributes() derived $numericValue from the product's
 * own name for every category, including Game Keys. "7 Days to Die Steam
 * Key GLOBAL" produced numericValue "7", which then matched as a whole
 * word inside G2G's real "7 Days to Die_Platform_Deno" options --
 * "7 Days to Die - Key" and "7 Days to Die 2-Pack - Key" both restate the
 * title verbatim and both scored the same false +2, tying, while the
 * actually-correct "Base Game" option (stating no number at all) scored
 * zero and lost the tie entirely. Confirmed live for product #3818.
 *
 * $numericValue/$currencyValue are now left null/empty for every Game Key
 * -- a title has no denomination to state in the first place -- while
 * every other category's existing numeric/currency matching (and the
 * missing-FX-rate safeguard) is unchanged.
 */
class GameKeyNumericDenominationFalsePositiveTest extends TestCase
{
    use RefreshDatabase;

    private function gameKeyProduct(string $name): Product
    {
        return Product::create([
            'slug'           => str($name)->slug()->value(),
            'name'           => $name,
            'category'       => 'Game Key',
            'store_category' => 'game_keys',
            'brand_slug'     => 'the fun pimps entertainment llc',
            'platform'       => 'Steam',
            'region_code'    => 'GLOBAL',
        ]);
    }

    private function giftCardProduct(string $name = 'Netflix 25 EUR EU'): Product
    {
        return Product::create([
            'slug'           => str($name)->slug()->value(),
            'name'           => $name,
            'price_incl_vat' => 25.00,
            'price_currency' => 'eur',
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
            'g2g-product-1',
            $product,
            null
        );
    }

    /**
     * 1. The exact live defect, isolated to two options: before this fix,
     * "Base Game" scored 0 while "7 Days to Die - Key" scored +2 purely
     * because the product's own leading "7" matched a word inside an
     * option that simply restates the title -- an arbitrary, coincidental
     * match with no real denomination meaning, yet strong enough to WIN
     * outright (no tie, since only one option had a nonzero score) and get
     * silently selected and published as the correct option. That is a
     * worse failure mode than merely refusing: a wrong attribute shipped
     * looking healthy. With $numericValue never derived for a Game Key,
     * both options now score 0 and the job correctly refuses rather than
     * publish an arbitrary match.
     */
    public function test_a_game_key_title_number_no_longer_wins_a_lookalike_option_by_accident(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL');

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [
            $this->group('7 Days to Die_Platform_Deno', [
                'Base Game',
                '7 Days to Die - Key',
            ]),
        ]);
    }

    /**
     * The exact live three-option shape: removing the false numeric signal
     * stops the two title-restating options from tying at +2 each, but a
     * genuinely signal-less three-way field (none of "Base Game",
     * "... - Key", "... 2-Pack - Key" states anything else to go on) must
     * still correctly refuse rather than guess -- this fix only removes
     * the false signal, it does not invent a new one to resolve a real,
     * remaining ambiguity.
     */
    public function test_the_live_three_option_shape_still_correctly_refuses_with_no_other_signal(): void
    {
        $product = $this->gameKeyProduct('7 Days to Die Steam Key GLOBAL');

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($product, [
            $this->group('7 Days to Die_Platform_Deno', [
                'Base Game',
                '7 Days to Die - Key',
                '7 Days to Die 2-Pack - Key',
            ]),
        ]);
    }

    /** 2. Existing denomination matching for a non-Game-Key product is completely unaffected. */
    public function test_a_non_game_key_denomination_match_still_works(): void
    {
        $attributes = $this->build($this->giftCardProduct('Netflix 25 EUR EU'), [
            $this->group('Denomination', ['EUR 10', 'EUR 25', 'EUR 50']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('eur-25', $attributes[0]['attribute_id']);
    }

    /** 3. The missing-FX-rate safeguard still refuses for a non-Game-Key product, unaffected by this fix. */
    public function test_the_missing_fx_rate_safeguard_still_refuses(): void
    {
        $this->withFxRates(['USD' => 1, 'EUR' => 1]);

        $this->expectException(AttributeUnresolvedException::class);

        $this->build($this->giftCardProduct('TestVoucher 1500 JPY GLOBAL'), [
            $this->group('Denomination', ['TestVoucher USD 10 (Global)']),
        ]);
    }

    private function withFxRates(array $rates): void
    {
        $this->app->instance(CurrencyConverter::class, new CurrencyConverter(rates: $rates));
    }
}
