<?php

namespace Database\Seeders;

use App\Models\MarkupRule;
use Illuminate\Database\Seeder;

class MarkupRuleSeeder extends Seeder
{
    /**
     * firstOrCreate, not updateOrCreate: this only fills in a tier that is
     * genuinely missing. Re-running it (e.g. a later `db:seed` on an
     * environment that already has these) must never reset an operator's own
     * edited markup_percentage/is_active back to these defaults.
     */
    public function run(): void
    {
        MarkupRule::firstOrCreate(
            ['min_discount' => 0.00, 'max_discount' => 10.00],
            ['label' => 'Baseline', 'markup_percentage' => 20.00, 'is_active' => true]
        );

        MarkupRule::firstOrCreate(
            ['min_discount' => 11.00, 'max_discount' => 20.00],
            ['label' => 'Accelerated', 'markup_percentage' => 30.00, 'is_active' => true]
        );

        MarkupRule::firstOrCreate(
            ['min_discount' => 20.01, 'max_discount' => 100.00],
            ['label' => 'Max Leverage', 'markup_percentage' => 35.00, 'is_active' => true]
        );
    }
}