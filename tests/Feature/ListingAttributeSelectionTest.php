<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Services\CurrencyConverter;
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

    // ------------------------------------------------------- a single option

    /**
     * A required dependent group with exactly one real option is not a
     * guess -- there is nothing to choose between. G2G's own shape: a
     * title with no edition/DLC variants still nests a "_Deno" group under
     * its platform pick, offering only "Base Game". That one option's name
     * states no number, currency, or brand text for the heuristic above to
     * match, so it used to be refused purely for lacking a score, even
     * though selecting the only entry present carries none of the coin-flip
     * risk a genuine multi-option tie does.
     */
    public function test_a_required_group_with_exactly_one_option_is_selected_automatically(): void
    {
        $attributes = $this->build($this->product(), [
            $this->group('Platform_Deno', ['Base Game']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('base-game', $attributes[0]['attribute_id']);
    }

    /** Multiple options that all score zero must still be refused -- this never widens past exactly one. */
    public function test_multiple_zero_score_options_are_still_refused_not_just_the_first(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $this->build($this->product(), [
            $this->group('Platform_Deno', ['Base Game', 'Deluxe Edition']),
        ]);
    }

    /**
     * A lock that does not match the only option present must still refuse,
     * never let the single-option fallback silently select that option in
     * place of the operator's own explicit (if mismatched) instruction.
     */
    public function test_a_mismatched_lock_still_refuses_even_with_a_single_option_present(): void
    {
        $product = $this->product();

        $this->expectException(AttributeUnresolvedException::class);

        $this->build(
            $product,
            [$this->group('Platform_Deno', ['Base Game'])],
            $this->override($product, ['locked_platform' => 'xbox'])
        );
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

    // ------------------------------------- locked-value word boundary (2771)

    /**
     * The exact defect found for product 2771 (Steam Wallet): a locked value of
     * 5 is a plain textual substring of "50", so the old code matched "Steam
     * Wallet Code USD 50" -- a 10x pricing error -- before ever reaching the
     * correct "USD 5" further down the option list. The number now has to
     * stand as its own token, the same word-boundary rule scoreAttributeName()
     * already applies to the unlocked heuristic.
     */
    public function test_a_locked_value_of_5_matches_usd_5_not_usd_50(): void
    {
        $product = $this->product('Steam 5 USD');

        $attributes = $this->build(
            $product,
            [$this->group('Steam Wallet Code (Global)', [
                'Steam Wallet Code USD 100 (Global)',
                'Steam Wallet Code USD 50 (Global)',
                'Steam Wallet Code USD 30 (Global)',
                'Steam Wallet Code USD 25 (Global)',
                'Steam Wallet Code USD 20 (Global)',
                'Steam Wallet Code USD 10 (Global)',
                'Steam Wallet Code USD 5 (Global)',
                'Steam Wallet Code USD 1 (Global)',
            ])],
            $this->override($product, ['locked_platform' => 'Steam', 'locked_value' => 5])
        );

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('usd-5-global', $attributes[0]['attribute_id']);
    }

    /** Same defect, the other direction: "10" is also a textual substring of "100". */
    public function test_a_locked_value_of_10_matches_usd_10_not_usd_100(): void
    {
        $product = $this->product('Steam 10 USD');

        $attributes = $this->build(
            $product,
            [$this->group('Steam Wallet Code (Global)', [
                'Steam Wallet Code USD 100 (Global)',
                'Steam Wallet Code USD 10 (Global)',
            ])],
            $this->override($product, ['locked_platform' => 'Steam', 'locked_value' => 10])
        );

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('usd-10-global', $attributes[0]['attribute_id']);
    }

    // ------------------------------------------- nested dependent groups (4007)

    /**
     * The #4007 defect: G2G's schema is not flat. Picking "PC - Steam" in a
     * platform group reveals a second, entirely separate required group
     * (sub_attribute_group_list) that appears nowhere in the top-level
     * attribute_group_list -- upsertOffer() rejected the offer with "missing
     * dependent attribute_group_id" because it was never even seen, let alone
     * resolved and included. The real shape (3DMark_Platform -> "PC - Steam"
     * -> 3DMark_Platform_Deno) is reproduced generically here: nothing in the
     * job itself is keyed to "3DMark" or "Steam", only this fixture is.
     */
    public function test_a_dependent_group_nested_under_the_selected_attribute_is_resolved_and_included(): void
    {
        $product = $this->product('TestBrand 25 Key GLOBAL');

        $platformGroup = [
            'attribute_group_id'   => 'plat-grp',
            'attribute_group_name' => 'TestBrand_Platform',
            'is_required'          => 1,
            'attribute_list'       => [
                [
                    'attribute_id'             => 'attr-pc',
                    'attribute_name'           => 'PC - Steam',
                    'sub_attribute_group_list' => [
                        [
                            'attribute_group_id'   => 'deno-grp',
                            'attribute_group_name' => 'TestBrand_Denomination',
                            'is_required'          => 1,
                            'attribute_list'       => [
                                ['attribute_id' => 'attr-deno-10', 'attribute_name' => 'TestBrand 10 - Key'],
                                ['attribute_id' => 'attr-deno-25', 'attribute_name' => 'TestBrand 25 - Key'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $attributes = $this->build(
            $product,
            [$platformGroup],
            $this->override($product, ['locked_platform' => 'pc'])
        );

        $this->assertCount(2, $attributes, 'Both the parent selection and its dependent group must be in the offer payload');

        $this->assertSame('plat-grp', $attributes[0]['attribute_group_id']);
        $this->assertSame('attr-pc', $attributes[0]['attribute_id']);

        $this->assertSame('deno-grp', $attributes[1]['attribute_group_id']);
        $this->assertSame('attr-deno-25', $attributes[1]['attribute_id'], 'The heuristic must still read "25" from the product name for the nested group');

        // The dependent group must be cached the same way a top-level one is,
        // so a later sync (or the admin UI) can see it exists at all.
        $this->assertDatabaseHas('g2g_product_attribute_groups', [
            'attribute_group_id' => 'deno-grp',
            'product_id'         => 'g2g-product-1',
        ]);

        $this->assertDatabaseHas('g2g_product_attribute_relations', [
            'product_id'           => 'g2g-product-1',
            'attribute_group_id'   => 'deno-grp',
            'attribute_id'         => 'attr-deno-25',
            'parent_attribute_id'  => 'attr-pc',
        ]);
    }

    /** A sibling attribute's own dependent group must never be touched -- only the branch actually selected. */
    public function test_a_dependent_group_under_an_unselected_sibling_attribute_is_never_processed(): void
    {
        $product = $this->product('TestBrand 25 Key GLOBAL');

        $platformGroup = [
            'attribute_group_id'   => 'plat-grp',
            'attribute_group_name' => 'TestBrand_Platform',
            'is_required'          => 1,
            'attribute_list'       => [
                [
                    'attribute_id'             => 'attr-pc',
                    'attribute_name'           => 'PC - Steam',
                    'sub_attribute_group_list' => [
                        [
                            'attribute_group_id'   => 'pc-deno-grp',
                            'attribute_group_name' => 'PC Deno',
                            'is_required'          => 1,
                            'attribute_list'       => [
                                ['attribute_id' => 'attr-pc-deno-25', 'attribute_name' => 'TestBrand 25 - Key'],
                            ],
                        ],
                    ],
                ],
                [
                    'attribute_id'             => 'attr-xbox',
                    'attribute_name'           => 'Xbox',
                    'sub_attribute_group_list' => [
                        [
                            'attribute_group_id'   => 'xbox-deno-grp',
                            'attribute_group_name' => 'Xbox Deno',
                            'is_required'          => 1,
                            'attribute_list'       => [
                                ['attribute_id' => 'attr-xbox-deno-25', 'attribute_name' => 'TestBrand 25 - Key'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $attributes = $this->build(
            $product,
            [$platformGroup],
            $this->override($product, ['locked_platform' => 'pc'])
        );

        $groupIds = array_column($attributes, 'attribute_group_id');

        $this->assertContains('pc-deno-grp', $groupIds);
        $this->assertNotContains('xbox-deno-grp', $groupIds);

        $this->assertDatabaseMissing('g2g_product_attribute_groups', ['attribute_group_id' => 'xbox-deno-grp']);
    }

    // ---------------------------------- locked-attribute word boundary (4007)

    /**
     * The exact defect found validating #4007's dependent group: a locked
     * platform of "pc" is a plain textual substring of "PCMark", so the old
     * code matched "3DMark + PCMark 10 + VRMark - Key" -- an unrelated bundle
     * option -- before ever considering it wasn't the right denomination at
     * all. "pc" now has to stand as its own token, the same rule already
     * applied to locked numeric values.
     */
    public function test_a_locked_platform_of_pc_matches_pc_steam_but_not_pcmark(): void
    {
        $product = $this->product();

        $attributes = $this->build(
            $product,
            [$this->group('Platform', ['PC - Steam', '3DMark + PCMark 10 + VRMark - Key', 'Xbox'])],
            $this->override($product, ['locked_platform' => 'pc'])
        );

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('pc-steam', $attributes[0]['attribute_id']);
    }

    /** With the false match removed, no option is left, so it refuses rather than guessing at the bundle. */
    public function test_a_locked_platform_of_pc_refuses_when_only_pcmark_is_offered(): void
    {
        $product = $this->product();

        $this->expectException(AttributeUnresolvedException::class);

        $this->build(
            $product,
            [$this->group('Platform', ['3DMark + PCMark 10 + VRMark - Key', 'Xbox'])],
            $this->override($product, ['locked_platform' => 'pc'])
        );
    }

    // -------------------------------------------- override routing (4007)

    /**
     * The exact defect found validating #4007 after the word-boundary fix:
     * the dependent group is genuinely named "3DMark_Platform_Deno" by G2G --
     * it inherits "Platform" from the group it hangs off, but it answers a
     * denomination question, not a platform one. Matching group names by
     * substring alone still routed the platform lock to it, so it either
     * false-matched or (after the word-boundary fix) refused outright even
     * though the product's own denomination signal was right there in its
     * name. A dependent group must never be treated as a platform group no
     * matter what it's named -- only whether it was reached through another
     * attribute's sub_attribute_group_list decides that, generically, for any
     * group name.
     */
    public function test_locked_platform_only_applies_to_the_real_platform_group_not_a_nested_group_named_after_it(): void
    {
        $product = $this->product('TestBrand 25 Key GLOBAL');

        $platformGroup = [
            'attribute_group_id'   => 'plat-grp',
            'attribute_group_name' => 'TestBrand_Platform',
            'is_required'          => 1,
            'attribute_list'       => [
                [
                    'attribute_id'             => 'attr-pc',
                    'attribute_name'           => 'PC - Steam',
                    'sub_attribute_group_list' => [
                        [
                            // Named after its parent, exactly like G2G's real
                            // "3DMark_Platform_Deno" -- still contains "platform".
                            'attribute_group_id'   => 'deno-grp',
                            'attribute_group_name' => 'TestBrand_Platform_Deno',
                            'is_required'          => 1,
                            'attribute_list'       => [
                                ['attribute_id' => 'attr-deno-10', 'attribute_name' => 'TestBrand 10 - Key'],
                                ['attribute_id' => 'attr-deno-25', 'attribute_name' => 'TestBrand 25 - Key'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $attributes = $this->build(
            $product,
            [$platformGroup],
            // Only a platform is locked -- no locked_value at all, so if the
            // lock incorrectly reached the nested group, it would either
            // false-match "TestBrand 10 - Key" et al (it doesn't contain "pc")
            // or throw refusing to guess. Either way, this proves it never
            // engages: the nested group must resolve on its own via the
            // ordinary denomination heuristic instead.
            $this->override($product, ['locked_platform' => 'pc'])
        );

        $this->assertCount(2, $attributes);
        $this->assertSame('plat-grp', $attributes[0]['attribute_group_id']);
        $this->assertSame('attr-pc', $attributes[0]['attribute_id']);

        $this->assertSame('deno-grp', $attributes[1]['attribute_group_id']);
        $this->assertSame('attr-deno-25', $attributes[1]['attribute_id'], 'The platform lock must not have reached the nested group -- it must resolve via the ordinary "25" heuristic instead');
    }

    // ---------------------------------------- parent/child attribute_list (422)

    /**
     * The live-verified Apple defect: an attribute_list entry can itself be a
     * parent grouping ("Apple Music Plays") carrying the real, submittable
     * options one level down in its own sub_attribute_list ("25,000 Music
     * Plays" et al) rather than being a leaf itself -- upsertOffer() rejects
     * a parent's own id outright ("cannot use parent_id 'X' as attribute_id").
     * The parent still wins the ordinary heuristic here (its own name
     * matches the product's own number), but its id must never reach
     * offer_attributes -- only its child's id, found the same way one level
     * down, may.
     */
    public function test_a_parent_attribute_with_children_resolves_to_the_child_id_not_the_parent(): void
    {
        $group = [
            'attribute_group_id'   => 'grp-1',
            'attribute_group_name' => 'Engagement',
            'is_required'          => 1,
            'attribute_list'       => [
                [
                    'attribute_id'   => 'parent-installs',
                    'attribute_name' => 'App Store Installs',
                    'sub_attribute_list' => [
                        ['attribute_id' => 'child-installs-50', 'attribute_name' => '50 App Installs'],
                    ],
                ],
                [
                    'attribute_id'   => 'parent-plays',
                    'attribute_name' => 'TestBrand 25 Music Plays',
                    'sub_attribute_list' => [
                        ['attribute_id' => 'child-plays-25', 'attribute_name' => 'TestBrand 25 Small Bundle'],
                        ['attribute_id' => 'child-plays-other', 'attribute_name' => 'TestBrand Large Bundle'],
                    ],
                ],
            ],
        ];

        $attributes = $this->build($this->product('TestBrand 25 GLOBAL'), [$group]);

        $this->assertCount(1, $attributes);
        $this->assertSame('grp-1', $attributes[0]['attribute_group_id']);
        $this->assertSame('child-plays-25', $attributes[0]['attribute_id'], 'Must be the child, never the parent id "parent-plays"');

        $this->assertDatabaseHas('g2g_product_attribute_relations', [
            'attribute_group_id'  => 'grp-1',
            'attribute_id'        => 'child-plays-25',
            'parent_attribute_id' => 'parent-plays',
        ]);
    }

    /**
     * A lock resolving to a parent must descend the same way an unlocked
     * heuristic pick does. Real shape: an operator locks the platform
     * ("apple"), which correctly picks the "Apple Music Plays" parent over
     * "Google Play Points" -- but the parent's own id still isn't a valid
     * answer, so the actual denomination child must still be found beneath
     * it via the ordinary heuristic.
     */
    public function test_a_locked_parent_resolves_to_a_child_never_the_parent_id(): void
    {
        $group = [
            'attribute_group_id'   => 'grp-2',
            'attribute_group_name' => 'Engagement Platform',
            'is_required'          => 1,
            'attribute_list'       => [
                [
                    'attribute_id'   => 'parent-apple',
                    'attribute_name' => 'Apple Music Plays',
                    'sub_attribute_list' => [
                        ['attribute_id' => 'child-apple-25', 'attribute_name' => '25000 Music Plays'],
                        ['attribute_id' => 'child-apple-50', 'attribute_name' => '50000 Music Plays'],
                    ],
                ],
                [
                    'attribute_id'   => 'parent-google',
                    'attribute_name' => 'Google Play Points',
                    'sub_attribute_list' => [
                        ['attribute_id' => 'child-google-25', 'attribute_name' => '25000 Points'],
                    ],
                ],
            ],
        ];

        $product = $this->product('TestBrand 25000 GLOBAL');

        $attributes = $this->build($product, [$group], $this->override($product, ['locked_platform' => 'apple']));

        $this->assertCount(1, $attributes);
        $this->assertSame('child-apple-25', $attributes[0]['attribute_id'], 'Must descend past the locked parent to its child, never submit "parent-apple"');

        // Only the locked branch is ever descended into -- Google's own child
        // must never have been touched, same rule sub_attribute_group_list
        // recursion already follows.
        $this->assertDatabaseMissing('g2g_product_attribute_relations', [
            'attribute_id' => 'child-google-25',
        ]);
    }

    /** A group with no sub_attribute_list anywhere in it must resolve exactly as it always has -- the new descent loop is a no-op here. */
    public function test_a_flat_attribute_list_is_unaffected(): void
    {
        $attributes = $this->build($this->product('TestBrand 25 EUR'), [
            $this->group('Denomination', ['EUR 10', 'EUR 25', 'EUR 50']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('eur-25', $attributes[0]['attribute_id']);
    }

    /**
     * The parent scores well enough to be picked, but none of its own
     * children can be confidently told apart -- the parent's id must still
     * never be used as a fallback. Same "no arbitrary fallback" rule as an
     * ordinary undecidable flat group, just one level deeper.
     */
    public function test_a_parent_whose_children_cannot_be_confidently_chosen_is_held_for_review(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $group = [
            'attribute_group_id'   => 'grp-4',
            'attribute_group_name' => 'Engagement',
            'is_required'          => 1,
            'attribute_list'       => [
                [
                    'attribute_id'   => 'parent-x',
                    'attribute_name' => 'TestBrand 25 Bundle',
                    'sub_attribute_list' => [
                        ['attribute_id' => 'child-x1', 'attribute_name' => 'Bundle Option One'],
                        ['attribute_id' => 'child-x2', 'attribute_name' => 'Bundle Option Two'],
                    ],
                ],
            ],
        ];

        $this->build($this->product('TestBrand 25 GLOBAL'), [$group]);
    }

    // ---------------------------------------------- bare-titled products (#11)

    private function productWithFaceValue(string $name, ?float $faceValue, ?string $currency, ?string $brandSlug = null): Product
    {
        return Product::create([
            'slug'                => str($name)->slug().'-'.uniqid(),
            'name'                => $name,
            'face_value_amount'   => $faceValue,
            'face_value_currency' => $currency,
            'brand_slug'          => $brandSlug,
        ]);
    }

    /**
     * The #11 defect: "App Store & iTunes France" states no amount anywhere
     * in its own name, even though face_value_amount/face_value_currency are
     * correctly stored. The name-only heuristic used to see nothing at all
     * and refuse every option identically -- the stored value must now be
     * read as a fallback, never overriding a name that does state one.
     */
    public function test_a_bare_titled_product_falls_back_to_its_stored_face_value(): void
    {
        $product = $this->productWithFaceValue('App Store & iTunes France', 5.00, 'EUR');

        $attributes = $this->build($product, [
            $this->group('Apple (FR)', ['Apple Gift Card EUR 5 (FR)', 'Apple Gift Card EUR 10 (FR)']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('eur-5-fr', $attributes[0]['attribute_id']);
    }

    /** A name that already states its own amount is never overridden by the stored face value. */
    public function test_a_name_stated_amount_still_wins_over_the_stored_face_value(): void
    {
        $product = $this->productWithFaceValue('Netflix 25 EUR EU', 10.00, 'EUR');

        $attributes = $this->build($product, [
            $this->group('Denomination', ['EUR 10', 'EUR 25']),
        ]);

        $this->assertStringContainsString('eur-25', $attributes[0]['attribute_id'], 'The name says 25, so the stored 10 must not win');
    }

    /**
     * The second half of #11: even with the amount now resolved, "Apple Gift
     * Card" and "iTunes Gift Card" both offer the same "EUR 5" and tie on
     * amount/currency alone. The product's own brand_slug is what actually
     * distinguishes them -- generic (any brand_slug, any pair of sibling
     * wordings), nothing here names Apple specifically.
     */
    public function test_brand_slug_breaks_a_tie_between_identically_priced_sibling_options(): void
    {
        $product = $this->productWithFaceValue('App Store & iTunes France', 5.00, 'EUR', 'apple');

        $group = [
            'attribute_group_id'   => 'grp-apple',
            'attribute_group_name' => 'Apple (FR)',
            'is_required'          => 1,
            'attribute_list'       => [
                [
                    'attribute_id'   => 'apple-parent',
                    'attribute_name' => 'Apple Gift Card',
                    'sub_attribute_list' => [
                        ['attribute_id' => 'apple-5', 'attribute_name' => 'Apple Gift Card EUR 5 (FR)'],
                        ['attribute_id' => 'apple-10', 'attribute_name' => 'Apple Gift Card EUR 10 (FR)'],
                    ],
                ],
                [
                    'attribute_id'   => 'itunes-parent',
                    'attribute_name' => 'iTunes Gift Card',
                    'sub_attribute_list' => [
                        ['attribute_id' => 'itunes-5', 'attribute_name' => 'iTunes Gift Card EUR 5 (FR)'],
                        ['attribute_id' => 'itunes-10', 'attribute_name' => 'iTunes Gift Card EUR 10 (FR)'],
                    ],
                ],
            ],
        ];

        $attributes = $this->build($product, [$group]);

        $this->assertCount(1, $attributes);
        $this->assertSame('apple-5', $attributes[0]['attribute_id'], 'brand_slug=apple must pick the Apple branch, and the amount must still pick EUR 5 within it');
    }

    /** Without a brand_slug at all, two identically-priced, differently-worded siblings still tie and are held for review -- no guess is invented. */
    public function test_without_a_brand_slug_the_sibling_tie_is_still_held_for_review(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $product = $this->productWithFaceValue('App Store & iTunes France', 5.00, 'EUR', null);

        $group = [
            'attribute_group_id'   => 'grp-apple',
            'attribute_group_name' => 'Apple (FR)',
            'is_required'          => 1,
            'attribute_list'       => [
                ['attribute_id' => 'apple-parent', 'attribute_name' => 'Apple Gift Card', 'sub_attribute_list' => [
                    ['attribute_id' => 'apple-5', 'attribute_name' => 'Apple Gift Card EUR 5 (FR)'],
                ]],
                ['attribute_id' => 'itunes-parent', 'attribute_name' => 'iTunes Gift Card', 'sub_attribute_list' => [
                    ['attribute_id' => 'itunes-5', 'attribute_name' => 'iTunes Gift Card EUR 5 (FR)'],
                ]],
            ],
        ];

        $this->build($product, [$group]);
    }

    /** A brand_slug that is merely a substring of an unrelated option must never win -- the same word-boundary guard the numeric check already has. */
    public function test_brand_slug_is_word_boundary_matched_not_a_bare_substring(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        // brand_slug "pc" must not win "PCMark Bundle" purely by substring containment.
        $product = $this->productWithFaceValue('TestBrand Bundle', null, null, 'pc');

        $group = [
            'attribute_group_id'   => 'grp-pc',
            'attribute_group_name' => 'Platform',
            'is_required'          => 1,
            'attribute_list'       => [
                ['attribute_id' => 'a', 'attribute_name' => 'PCMark Bundle'],
                ['attribute_id' => 'b', 'attribute_name' => 'Console Bundle'],
            ],
        ];

        $this->build($product, [$group]);
    }

    // ------------------------------------------- currency-aware fallback

    /** Binds a CurrencyConverter with fixed, test-only rates -- never a live HTTP call. */
    private function withFxRates(array $rates): void
    {
        $this->app->instance(CurrencyConverter::class, new CurrencyConverter(rates: $rates));
    }

    /**
     * The Mifinity defect: G2G only lists this brand in a handful of fixed
     * USD (or other single-currency) amounts, while a supplier can price the
     * same real voucher in the buyer's own local currency. No literal text
     * match can ever bridge that -- only a real conversion can. A single
     * candidate landing within tolerance, once converted, must resolve.
     */
    public function test_a_cross_currency_denomination_within_tolerance_resolves(): void
    {
        $this->withFxRates(['JPY' => 150]);

        $attributes = $this->build($this->product('TestVoucher 1500 JPY GLOBAL'), [
            $this->group('Denomination', ['TestVoucher USD 10 (Global)']),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('usd-10-global', $attributes[0]['attribute_id']);
    }

    /** A candidate outside tolerance, however much closer than every alternative, is never selected. */
    public function test_a_cross_currency_denomination_outside_tolerance_stays_unresolved(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $this->withFxRates(['JPY' => 150]);

        $this->build($this->product('TestVoucher 3000 JPY GLOBAL'), [
            $this->group('Denomination', ['TestVoucher USD 10 (Global)', 'TestVoucher USD 25 (Global)']),
        ]);
    }

    /** Two candidates both landing inside tolerance is not evidence of which is right -- "closest wins" is never used. */
    public function test_multiple_candidates_within_tolerance_stay_unresolved(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $this->withFxRates(['JPY' => 150, 'EUR' => 1, 'GBP' => 1]);

        $this->build($this->product('TestVoucher 1500 JPY GLOBAL'), [
            $this->group('Denomination', ['TestVoucher EUR 10 (X)', 'TestVoucher GBP 10 (Y)']),
        ]);
    }

    /** A currency CurrencyConverter has no rate for is skipped, never guessed at. */
    public function test_a_missing_fx_rate_stays_unresolved(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        // Deliberately does not include JPY -- a non-empty rates array so
        // CurrencyConverter never falls through to a live HTTP fetch.
        $this->withFxRates(['USD' => 1, 'EUR' => 1]);

        $this->build($this->product('TestVoucher 1500 JPY GLOBAL'), [
            $this->group('Denomination', ['TestVoucher USD 10 (Global)']),
        ]);
    }

    /**
     * The exact real defect, live-verified: Mifinity's "Global" G2G product
     * only offers 10 or 25 USD. A 6000 JPY voucher converts to roughly $39 --
     * nowhere near either. A correct fix must NOT resolve this by picking
     * the "closest" option; there is no real match here at all.
     */
    public function test_mifinity_6000_jpy_stays_unresolved(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $this->withFxRates(['JPY' => 157]);

        $product = $this->productWithFaceValue('mifinity 6000 JPY WW', 6000.00, 'JPY', 'mifinity');

        $this->build($product, [
            $this->group('Mifinity (Global)', [
                'Mifinity eVoucher USD 25 (Global)',
                'Mifinity eVoucher USD 10 (Global)',
            ]),
        ]);
    }

    /** Same defect, the other real product: 8500 INR converts to roughly $91 -- nowhere near either option either. */
    public function test_mifinity_8500_inr_stays_unresolved(): void
    {
        $this->expectException(AttributeUnresolvedException::class);

        $this->withFxRates(['INR' => 96]);

        $product = $this->productWithFaceValue('mifinity 8500 INR WW', 8500.00, 'INR', 'mifinity');

        $this->build($product, [
            $this->group('Mifinity (Global)', [
                'Mifinity eVoucher USD 25 (Global)',
                'Mifinity eVoucher USD 10 (Global)',
            ]),
        ]);
    }

    /**
     * The #2074/#2083 shape: 1000 INR converts to roughly $10.75 -- genuinely
     * the same voucher, just priced locally, off from "USD 10" by ~7% (this
     * suite's test environment fixes FX_BUFFER_PERCENT=0 -- see phpunit.xml
     * -- for deterministic assertions; a live buffer would widen the gap
     * further, only making the point stronger). At the default 5% tolerance
     * this still correctly stays unresolved; widening the configured
     * tolerance is what a real operator decision to accept that margin
     * looks like, and only then does it resolve -- proving the tolerance is
     * actually configurable and load-bearing, not a hidden constant.
     */
    public function test_a_close_cross_currency_match_resolves_only_once_tolerance_permits_it(): void
    {
        $this->withFxRates(['INR' => 93]);

        $product = $this->productWithFaceValue('mifinity 1000 INR WW', 1000.00, 'INR', 'mifinity');
        $groups  = [
            $this->group('Mifinity (Global)', [
                'Mifinity eVoucher USD 25 (Global)',
                'Mifinity eVoucher USD 10 (Global)',
            ]),
        ];

        // At the default tolerance, the ~7% gap is not close enough.
        try {
            $this->build($product, $groups);
            $this->fail('Expected the default tolerance to refuse this match.');
        } catch (AttributeUnresolvedException $e) {
            // expected
        }

        // An operator who decides that margin is acceptable widens the
        // configured tolerance -- only then does it resolve.
        config(['services.currency.fx_face_value_tolerance_percent' => 10]);

        $attributes = $this->build($product, $groups);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('usd-10-global', $attributes[0]['attribute_id']);
    }

    // ------------------------------ comma-formatted denominations (2100)

    /**
     * The #2100 defect: "Mobile Legends 6012 Diamonds" scored 0 against every
     * one of G2G's own 16 real options, including the exact "Mobile Legends
     * 6,012 Diamonds (Global)" match, because \b6012\b never matches text
     * containing "6,012" -- the comma splits it into "6" and "012". Not a
     * near-miss: every option at or above 1,000 fails identically, regardless
     * of product or currency, since G2G formats large numbers with thousands
     * commas. Reproduced with the real 16-option shape reported live, not a
     * trimmed-down fixture, so a fix that only handles one option in
     * isolation can't pass by accident.
     */
    public function test_a_comma_formatted_denomination_is_matched_among_the_real_mobile_legends_options(): void
    {
        $attributes = $this->build($this->product('Mobile Legends 6012 Diamonds'), [
            $this->group('Mobile Legends (Global)', [
                'Mobile Legends 12,000 Diamonds (Global)',
                'Mobile Legends 6,012 Diamonds (Global)',
                'Mobile Legends 6,000 Diamonds (Global)',
                'Mobile Legends 3,005 Diamonds (Global)',
                'Mobile Legends 2,975 Diamonds (Global)',
                'Mobile Legends 1,783 Diamonds (Global)',
                'Mobile Legends 1,765 Diamonds (Global)',
                'Mobile Legends 1,167 Diamonds (Global)',
                'Mobile Legends 1,155 Diamonds (Global)',
                'Mobile Legends 571 Diamonds (Global)',
                'Mobile Legends 565 Diamonds (Global)',
                'Mobile Legends 278 Diamonds (Global)',
                'Mobile Legends 275 Diamonds (Global)',
                'Mobile Legends 56 Diamonds (Global)',
                'Mobile Legends 55 Diamonds (Global)',
                'Mobile Legends 11 Diamonds (Global)',
            ]),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('mobile-legends-6012-diamonds-global', $attributes[0]['attribute_id']);
    }

    /**
     * face_value_amount plays no part here -- confirmed in the investigation
     * that a monetary face value (this product's supplier states $100 USD,
     * the bundle's real retail price, nothing to do with the diamond count)
     * must never be read when the name already states its own number. Set
     * deliberately to a value that would pick the wrong option ("100
     * Diamonds" doesn't even exist in the list) if it were ever consulted.
     */
    public function test_the_stored_monetary_face_value_is_never_used_when_the_name_states_its_own_number(): void
    {
        $product = $this->productWithFaceValue('Mobile Legends 6012 Diamonds', 100.00, 'USD');

        $attributes = $this->build($product, [
            $this->group('Mobile Legends (Global)', [
                'Mobile Legends 6,012 Diamonds (Global)',
                'Mobile Legends 100 Diamonds (Global)',
            ]),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('mobile-legends-6012-diamonds-global', $attributes[0]['attribute_id']);
    }

    /** Plain (non-comma) numbers must keep matching exactly as before -- the fix must not require a comma to work. */
    public function test_a_plain_non_comma_denomination_still_matches(): void
    {
        $attributes = $this->build($this->product('Mobile Legends 571 Diamonds'), [
            $this->group('Mobile Legends (Global)', [
                'Mobile Legends 571 Diamonds (Global)',
                'Mobile Legends 55 Diamonds (Global)',
            ]),
        ]);

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('mobile-legends-571-diamonds-global', $attributes[0]['attribute_id']);
    }

    /**
     * The same comma defect, via a locked value instead of the unlocked
     * heuristic. "Mobile Legends (Global)" is a brand-named group exactly
     * like "1-800-FLOWERS (US)" -- it needs a matching locked_platform too,
     * same as test_a_locked_value_resolves_a_brand_named_group(), or the
     * lock never routes to this group at all.
     */
    public function test_a_locked_value_matches_a_comma_formatted_option(): void
    {
        $product = $this->product('Mobile Legends Diamonds');

        $attributes = $this->build(
            $product,
            [$this->group('Mobile Legends (Global)', [
                'Mobile Legends 12,000 Diamonds (Global)',
                'Mobile Legends 6,012 Diamonds (Global)',
            ])],
            $this->override($product, ['locked_platform' => 'Mobile Legends', 'locked_value' => 6012])
        );

        $this->assertCount(1, $attributes);
        $this->assertStringContainsString('mobile-legends-6012-diamonds-global', $attributes[0]['attribute_id']);
    }
}
