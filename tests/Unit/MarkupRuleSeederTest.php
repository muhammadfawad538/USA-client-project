<?php

namespace Tests\Unit;

use App\Models\MarkupRule;
use Database\Seeders\MarkupRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The three standard discount tiers. Previously written but never called from
 * DatabaseSeeder, so a fresh environment only ever got the negative tier the
 * 2026-08-05 migration inserts directly.
 */
class MarkupRuleSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_the_three_standard_tiers(): void
    {
        (new MarkupRuleSeeder())->run();

        $this->assertDatabaseHas('markup_rules', ['min_discount' => 0, 'max_discount' => 10, 'markup_percentage' => 20]);
        $this->assertDatabaseHas('markup_rules', ['min_discount' => 11, 'max_discount' => 20, 'markup_percentage' => 30]);
        $this->assertDatabaseHas('markup_rules', ['min_discount' => 20.01, 'max_discount' => 100, 'markup_percentage' => 35]);
    }

    /** Running it twice (e.g. a later db:seed) must never reset an operator's own edit. */
    public function test_it_never_overwrites_an_already_customised_tier(): void
    {
        (new MarkupRuleSeeder())->run();

        $rule = MarkupRule::where('min_discount', 0)->where('max_discount', 10)->firstOrFail();
        $rule->update(['markup_percentage' => 99, 'is_active' => false]);

        (new MarkupRuleSeeder())->run();

        $rule->refresh();
        $this->assertEquals(99, $rule->markup_percentage);
        $this->assertFalse($rule->is_active);
    }

    /** DatabaseSeeder must actually call this -- that was the whole gap. */
    public function test_database_seeder_calls_the_markup_rule_seeder(): void
    {
        $this->artisan('db:seed')->assertSuccessful();

        $this->assertDatabaseHas('markup_rules', ['min_discount' => 0, 'max_discount' => 10]);
        $this->assertDatabaseHas('markup_rules', ['min_discount' => 11, 'max_discount' => 20]);
        $this->assertDatabaseHas('markup_rules', ['min_discount' => 20.01, 'max_discount' => 100]);
    }
}
