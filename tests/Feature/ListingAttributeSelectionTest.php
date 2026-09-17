<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Services\Exceptions\AttributeUnresolvedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Which option a product is listed against.
 *
 * The selector previously settled for `$group['attribute_list'][0]` whenever nothing
 * matched — the first option in the list, chosen arbitrarily. A product could
 * therefore publish against the wrong denomination or region and look perfectly
 * healthy, which is the original mismatch problem one level down.
 *
 * Now: a locked attribute wins, then the heuristic, and if a required option still
 * cannot be decided the product is held for review rather than guessed at.
 */
class ListingAttributeSelectionTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name = 'Netflix 25 EUR EU'): Product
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

    // ------------------------------------------------------ refusing to guess

    /**
     * The defect this replaced. Nothing in "Server Region" matches a Netflix gift
     * card, so the old code listed it against whichever region came first.
     */
    public function test_an_undecidable_required_attribute_is_refused_rather_than_guessed(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $this->build($this->product(), [
            $this->group('Server Region', ['Asia', 'Europe', 'North America']),
        ]);
    }

    /** The refusal names the group and the options, because a person has to act on it. */
    public function test_the_refusal_says_what_needs_deciding(): void
    {
        try {
            $this->build($this->product(), [$this->group('Server Region', ['Asia', 'Europe'])]);
            $this->fail('Expected the selector to refuse');
        } catch (AttributeUnresolvedException $e) {
            $this->assertStringContainsString('Server Region', $e->getMessage());
            $this->assertSame(['Asia', 'Europe'], $e->available);
        }
    }

    /** An optional attribute nobody can decide is simply left out, not refused. */
    public function test_an_optional_attribute_is_skipped_rather_than_refused(): void
    {
        $attributes = $this->build($this->product(), [
            $this->group('Gift Wrap', ['Yes', 'No'], required: false),
        ]);

        $this->assertSame([], $attributes);
    }

    /** The existing heuristic still works and is unaffected. */
    public function test_a_denomination_matching_the_product_is_still_chosen_automatically(): void
    {
        $attributes = $this->build($this->product('Netflix 25 EUR EU'), [
            $this->group('Denomination', ['EUR 10', 'EUR 25', 'EUR 50']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('eur-25', $attributes[0]['attribute_id']);
    }

    // ------------------------------------------------------------- locks win

    /** A locked region beats whatever the heuristic would have resolved. */
    public function test_a_locked_region_is_used(): void
    {
        $product = $this->product();

        $attributes = $this->build(
            $product,
            [$this->group('Server Region', ['Asia', 'Europe', 'North America'])],
            $this->override($product, ['locked_region' => 'Europe'])
        );

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('europe', $attributes[0]['attribute_id']);
    }

    /**
     * The one that matters most. Without this, the operator's decision is quietly
     * undone on the next sync and the listing goes back to being wrong.
     */
    public function test_a_lock_overrides_what_the_heuristic_would_have_picked(): void
    {
        $product = $this->product('Netflix 25 EUR EU');

        $attributes = $this->build(
            $product,
            [$this->group('Denomination', ['EUR 10', 'EUR 25', 'EUR 50'])],
            $this->override($product, ['locked_value' => 50, 'locked_value_currency' => 'EUR'])
        );

        $this->assertStringContainsString('eur-50', $attributes[0]['attribute_id'], 'The lock wins, not the 25 in the name');
    }

    /** Locked values are matched loosely, so 25 finds "EUR 25". */
    public function test_a_locked_value_matches_loosely(): void
    {
        $product = $this->product();

        $attributes = $this->build(
            $product,
            [$this->group('Face Value', ['EUR 10', 'EUR 25'])],
            $this->override($product, ['locked_value' => 25])
        );

        $this->assertStringContainsString('eur-25', $attributes[0]['attribute_id']);
    }

    /**
     * A lock the marketplace cannot satisfy is refused, not quietly ignored.
     * Falling back would publish against something the operator explicitly rejected.
     */
    public function test_a_lock_with_no_matching_option_is_refused(): void
    {
        $product = $this->product();

        $this->expectException(AttributeUnresolvedException::class);
        $this->expectExceptionMessageMatches('/no "Server Region" option matching the locked value "Antarctica"/');

        $this->build(
            $product,
            [$this->group('Server Region', ['Asia', 'Europe'])],
            $this->override($product, ['locked_region' => 'Antarctica'])
        );
    }

    /** A lock for a group that is not present simply does not apply. */
    public function test_a_lock_for_an_absent_group_is_ignored(): void
    {
        $product = $this->product('Netflix 25 EUR EU');

        $attributes = $this->build(
            $product,
            [$this->group('Denomination', ['EUR 25'])],
            $this->override($product, ['locked_platform' => 'PlayStation'])
        );

        $this->assertCount(1, $attributes);
    }

    /** Group names vary by marketplace, so matching them is deliberately loose. */
    public function test_group_names_are_matched_loosely(): void
    {
        $product = $this->product();
        $override = $this->override($product, ['locked_value' => 25]);

        foreach (['Denomination', 'Face Value', 'Card Amount'] as $groupName) {
            $attributes = $this->build($product, [$this->group($groupName, ['EUR 10', 'EUR 25'])], $override);

            $this->assertStringContainsString('eur-25', $attributes[0]['attribute_id'], $groupName.' should match the locked value');
        }
    }

    // ------------------------------------------------- brand-named groups (2918)

    /**
     * G2G names some groups after the brand itself rather than after what they
     * select -- "1-800-FLOWERS (US)" is really a denomination picker. Without
     * recognising that, a locked value never gets a chance to apply and the group
     * falls to the heuristic, which the next test shows also fails it.
     */
    public function test_a_locked_value_resolves_a_brand_named_group(): void
    {
        $product = $this->product('1-800-Flowers 75 USD');

        $attributes = $this->build(
            $product,
            [$this->group('1-800-FLOWERS (US)', [
                '1-800-FLOWERS Gift Card USD 25 (US)',
                '1-800-FLOWERS Gift Card USD 50 (US)',
                '1-800-FLOWERS Gift Card USD 75 (US)',
            ])],
            $this->override($product, ['locked_platform' => '1-800-Flowers', 'locked_value' => 75])
        );

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('75', $attributes[0]['attribute_id']);
    }

    /**
     * The exact defect reported for product 2918: "1-800-Flowers 75 USD" was
     * scored against "1" (from "1-800"), not "75", because \b\d+\b took the first
     * number in the name. Every option in the group shares that "1" prefix, so
     * scoring tied and the product was held for manual review. Reading the last
     * number instead resolves it automatically, without any lock.
     */
    public function test_the_heuristic_reads_the_denomination_not_the_brand_prefix(): void
    {
        $attributes = $this->build($this->product('1-800-Flowers 75 USD'), [
            $this->group('1-800-FLOWERS (US)', [
                '1-800-FLOWERS Gift Card USD 25 (US)',
                '1-800-FLOWERS Gift Card USD 50 (US)',
                '1-800-FLOWERS Gift Card USD 75 (US)',
            ]),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('75', $attributes[0]['attribute_id']);
    }
}
