<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'admin@digvault.net'],
            [
                'name' => 'Admin',
                'password' => Hash::make('Admin@123'),
                'role' => 'admin',
                'email_verified_at' => now(),
            ]
        );

        // The three standard discount-markup tiers. Was written but never
        // wired here, so a fresh environment got only the negative tier the
        // 2026-08-05 migration inserts directly -- updateOrCreate, so running
        // this again never duplicates or overwrites an operator's own edits
        // to an already-existing tier's percentage.
        $this->call(MarkupRuleSeeder::class);
    }
}
