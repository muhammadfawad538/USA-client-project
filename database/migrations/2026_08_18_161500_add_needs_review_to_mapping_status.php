<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A mapping can now be waiting on a person rather than broken.
 *
 * The status enum offered pending, synced and failed. A product held back because a
 * listing attribute needs choosing is none of those: it is not pending, since the
 * sync has run and got as far as it can; and calling it failed puts it among the
 * genuine faults and hides the one thing that would clear it, which is somebody
 * spending ten seconds on the Match Reviews screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return; // SQLite stores enums as plain text and needs no change.
        }

        DB::statement(
            "ALTER TABLE g2g_product_mappings MODIFY COLUMN status "
            ."ENUM('pending','synced','failed','needs_review') NOT NULL DEFAULT 'pending'"
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        // Anything mid-review becomes pending again rather than being lost to a
        // value the column no longer accepts.
        DB::table('g2g_product_mappings')->where('status', 'needs_review')->update(['status' => 'pending']);

        DB::statement(
            "ALTER TABLE g2g_product_mappings MODIFY COLUMN status "
            ."ENUM('pending','synced','failed') NOT NULL DEFAULT 'pending'"
        );
    }
};
