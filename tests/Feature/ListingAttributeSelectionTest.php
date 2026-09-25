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
}
