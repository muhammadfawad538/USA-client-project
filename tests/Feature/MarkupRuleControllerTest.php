<?php

namespace Tests\Feature;

use App\Models\MarkupRule;
use App\Models\Settings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Markup Rules screen: per-supplier/per-marketplace pricing tiers an
 * admin can view, tweak the percentage/active flag of, and now create,
 * rescope, and delete.
 */
class MarkupRuleControllerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    // -------------------------------------------------------------- index

    public function test_the_index_shows_both_marketplace_commissions(): void
    {
        // The 2026-08-05 migration seeds both keys directly with a '0'
        // default, so this updates rather than creates.
        Settings::updateOrCreate(['key' => 'pricing_commission_rate_g2g'], ['value' => '12.50']);
        Settings::updateOrCreate(['key' => 'pricing_commission_rate_g2a'], ['value' => '9.90']);

        // The preview table (and therefore the commission figures shown
        // alongside it) only renders when at least one priceable product
        // exists -- asserting against view data decouples this from that
        // unrelated display condition.
        $this->actingAs($this->admin())
            ->get(route('admin.markup.rules.index'))
            ->assertOk()
            ->assertViewHas('pricingSettings', fn ($settings) => $settings['commission'] === 12.5
                && $settings['commission_g2a'] === 9.9);
    }

    public function test_the_index_defaults_both_commissions_to_zero_when_unset(): void
    {
        $this->actingAs($this->admin())
            ->get(route('admin.markup.rules.index'))
            ->assertOk()
            ->assertViewHas('pricingSettings', fn ($settings) => $settings['commission'] === 0.0
                && $settings['commission_g2a'] === 0.0);
    }

    // -------------------------------------------------------------- store

    public function test_store_creates_a_new_scoped_rule(): void
    {
        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'label'             => 'G2A Deep Discount',
            'min_discount'      => 30,
            'max_discount'      => 100,
            'markup_percentage' => 40,
            'supplier_key'      => 'zendit',
            'marketplace'       => 'g2a',
            'is_active'         => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('markup_rules', [
            'label'             => 'G2A Deep Discount',
            'min_discount'      => 30,
            'max_discount'      => 100,
            'markup_percentage' => 40,
            'supplier_key'      => 'zendit',
            'marketplace'       => 'g2a',
            'is_active'         => true,
        ]);
    }

    public function test_store_allows_a_blank_scope_to_mean_applies_everywhere(): void
    {
        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 0,
            'max_discount'      => 5,
            'markup_percentage' => 15,
        ])->assertRedirect();

        $rule = MarkupRule::where('min_discount', 0)->where('max_discount', 5)->firstOrFail();

        $this->assertNull($rule->supplier_key);
        $this->assertNull($rule->marketplace);
        // Checkbox omitted entirely -- must not default to active.
        $this->assertFalse($rule->is_active);
    }

    public function test_store_rejects_a_range_where_min_is_not_below_max(): void
    {
        // The 2026-08-05 migration always inserts the negative tier directly,
        // so a fresh table is never truly empty -- the real assertion is that
        // this invalid submission did not add to it.
        $before = MarkupRule::count();

        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 50,
            'max_discount'      => 10,
            'markup_percentage' => 20,
        ])->assertSessionHasErrors(['min_discount', 'max_discount']);

        $this->assertSame($before, MarkupRule::count());
    }

    public function test_store_rejects_a_markup_above_100(): void
    {
        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 0,
            'max_discount'      => 10,
            'markup_percentage' => 150,
        ])->assertSessionHasErrors('markup_percentage');
    }

    // ------------------------------------------------------------ rescope

    public function test_rescope_changes_the_range_supplier_and_marketplace(): void
    {
        $rule = MarkupRule::create([
            'label' => 'Original', 'min_discount' => 0, 'max_discount' => 10,
            'markup_percentage' => 20, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.rescope', $rule), [
            'label'             => 'Renamed',
            'min_discount'      => 5,
            'max_discount'      => 15,
            'markup_percentage' => 25,
            'supplier_key'      => 'keybin',
            'marketplace'       => 'g2g',
        ])->assertRedirect();

        $rule->refresh();
        $this->assertSame('Renamed', $rule->label);
        $this->assertEquals(5, $rule->min_discount);
        $this->assertEquals(15, $rule->max_discount);
        $this->assertSame('keybin', $rule->supplier_key);
        $this->assertSame('g2g', $rule->marketplace);
    }

    public function test_rescope_does_not_touch_is_active_when_the_field_is_omitted(): void
    {
        $rule = MarkupRule::create([
            'min_discount' => 0, 'max_discount' => 10,
            'markup_percentage' => 20, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.rescope', $rule), [
            'min_discount'      => 0,
            'max_discount'      => 10,
            'markup_percentage' => 20,
        ]);

        $this->assertTrue($rule->refresh()->is_active, 'Rescoping the range must not silently disable an active rule');
    }

    // -------------------------------------------------------- range conflicts

    public function test_store_rejects_a_range_that_overlaps_an_existing_active_rule_in_the_same_scope(): void
    {
        MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 30, 'markup_percentage' => 20,
            'supplier_key' => 'zendit', 'marketplace' => 'g2a', 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 20,
            'max_discount'      => 40,
            'markup_percentage' => 25,
            'supplier_key'      => 'zendit',
            'marketplace'       => 'g2a',
            'is_active'         => '1',
        ])->assertSessionHasErrors('min_discount');

        $this->assertDatabaseMissing('markup_rules', ['min_discount' => 20, 'max_discount' => 40]);
    }

    /** Ranges that only touch at a shared boundary (the seeded Negative/Baseline shape) are adjacent, not a conflict. */
    public function test_store_allows_a_range_that_only_touches_an_existing_one_at_the_boundary(): void
    {
        MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 20, 'markup_percentage' => 20, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 20,
            'max_discount'      => 30,
            'markup_percentage' => 25,
            'is_active'         => '1',
        ])->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('markup_rules', ['min_discount' => 20, 'max_discount' => 30]);
    }

    /** A null (wildcard) supplier_key/marketplace on the NEW rule must still be checked -- it overlaps every existing scope. */
    public function test_store_rejects_an_unscoped_range_that_overlaps_a_specifically_scoped_one(): void
    {
        MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 30, 'markup_percentage' => 20,
            'supplier_key' => 'keybin', 'marketplace' => null, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 15,
            'max_discount'      => 25,
            'markup_percentage' => 22,
            // No supplier_key/marketplace -- applies to everything, including keybin.
            'is_active'         => '1',
        ])->assertSessionHasErrors('min_discount');
    }

    /** The reverse: a new SPECIFICALLY scoped rule must still conflict with an existing wildcard one. */
    public function test_store_rejects_a_scoped_range_that_overlaps_an_existing_unscoped_one(): void
    {
        MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 30, 'markup_percentage' => 20, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 15,
            'max_discount'      => 25,
            'markup_percentage' => 22,
            'supplier_key'      => 'relograde',
            'is_active'         => '1',
        ])->assertSessionHasErrors('min_discount');
    }

    /** A different supplier/marketplace scope never conflicts, even with an identical range. */
    public function test_store_allows_the_same_range_under_a_different_scope(): void
    {
        MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 30, 'markup_percentage' => 20,
            'supplier_key' => 'zendit', 'marketplace' => 'g2a', 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 10,
            'max_discount'      => 30,
            'markup_percentage' => 25,
            'supplier_key'      => 'keybin',
            'marketplace'       => 'g2a',
            'is_active'         => '1',
        ])->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('markup_rules', ['supplier_key' => 'keybin', 'min_discount' => 10, 'max_discount' => 30]);
    }

    /** An overlapping range is allowed when the existing rule it would conflict with is inactive. */
    public function test_store_allows_an_overlapping_range_against_an_inactive_rule(): void
    {
        MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 30, 'markup_percentage' => 20, 'is_active' => false,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 15,
            'max_discount'      => 25,
            'markup_percentage' => 22,
            'is_active'         => '1',
        ])->assertSessionDoesntHaveErrors();
    }

    /** An overlapping range is allowed when the NEW rule itself is being saved inactive -- it cannot be picked by resolveTier() either way. */
    public function test_store_allows_an_overlapping_range_when_the_new_rule_is_itself_inactive(): void
    {
        MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 30, 'markup_percentage' => 20, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.store'), [
            'min_discount'      => 15,
            'max_discount'      => 25,
            'markup_percentage' => 22,
            // is_active omitted -- the checkbox convention means "inactive".
        ])->assertSessionDoesntHaveErrors();
    }

    /** Rescoping a rule onto a range that overlaps a DIFFERENT active rule is refused. */
    public function test_rescope_rejects_a_range_that_would_newly_overlap_another_active_rule(): void
    {
        MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 30, 'markup_percentage' => 20, 'is_active' => true,
        ]);
        $toRescope = MarkupRule::create([
            'min_discount' => 40, 'max_discount' => 50, 'markup_percentage' => 20, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.rescope', $toRescope), [
            'min_discount'      => 20,
            'max_discount'      => 35,
            'markup_percentage' => 20,
        ])->assertSessionHasErrors('min_discount');

        $this->assertSame(40.0, (float) $toRescope->refresh()->min_discount, 'A rejected rescope must leave the rule unchanged');
    }

    /** Rescoping a rule must never conflict with ITSELF -- the conflict query excludes the rule being saved. */
    public function test_rescope_does_not_conflict_with_its_own_unchanged_range(): void
    {
        $rule = MarkupRule::create([
            'min_discount' => 10, 'max_discount' => 30, 'markup_percentage' => 20,
            'supplier_key' => 'zendit', 'is_active' => true,
        ]);

        $this->actingAs($this->admin())->post(route('admin.markup.rules.rescope', $rule), [
            'label'             => 'Renamed only',
            'min_discount'      => 10,
            'max_discount'      => 30,
            'markup_percentage' => 20,
            'supplier_key'      => 'zendit',
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame('Renamed only', $rule->refresh()->label);
    }

    // ------------------------------------------------------------- destroy

    public function test_destroy_removes_the_rule(): void
    {
        $rule = MarkupRule::create([
            'min_discount' => 0, 'max_discount' => 10,
            'markup_percentage' => 20, 'is_active' => true,
        ]);

        $this->actingAs($this->admin())
            ->delete(route('admin.markup.rules.destroy', $rule))
            ->assertRedirect();

        $this->assertDatabaseMissing('markup_rules', ['id' => $rule->id]);
    }

    // ------------------------------------------------- existing behaviour

    /** update()/autoSave() must still only ever touch percentage/active, unaffected by the new actions. */
    public function test_auto_save_still_only_updates_percentage_and_active(): void
    {
        $rule = MarkupRule::create([
            'label' => 'Keep Me', 'min_discount' => 0, 'max_discount' => 10,
            'markup_percentage' => 20, 'is_active' => true, 'supplier_key' => 'zendit',
        ]);

        $this->actingAs($this->admin())->postJson(route('admin.markup.rules.auto.save'), [
            'id'                 => $rule->id,
            'markup_percentage'  => 33,
            'is_active'          => 0,
        ])->assertOk()->assertJsonPath('status', true);

        $rule->refresh();
        $this->assertEquals(33, $rule->markup_percentage);
        $this->assertFalse($rule->is_active);
        $this->assertSame('Keep Me', $rule->label, 'autoSave must never touch scope fields');
        $this->assertSame('zendit', $rule->supplier_key, 'autoSave must never touch scope fields');
    }
}
