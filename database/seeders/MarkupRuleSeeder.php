<?php

namespace Database\Seeders;

use App\Models\MarkupRule;
use Illuminate\Database\Seeder;

class MarkupRuleSeeder extends Seeder
{
    public function run(): void
    {
        MarkupRule::updateOrCreate(
            ['min_discount' => 0.00, 'max_discount' => 10.00],
            ['markup_percentage' => 20.00, 'is_active' => true]
        );

        MarkupRule::updateOrCreate(
            ['min_discount' => 11.00, 'max_discount' => 20.00],
            ['markup_percentage' => 30.00, 'is_active' => true]
        );

        MarkupRule::updateOrCreate(
            ['min_discount' => 20.01, 'max_discount' => 100.00],
            ['markup_percentage' => 35.00, 'is_active' => true]
        );
    }
}