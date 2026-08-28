<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A mapping does not always have a marketplace product id.
 *
 * G2G needs an exact id. G2A and Eneba match on a text search instead, so a mapping
 * for those carries a search term and no id at all. The column was NOT NULL, which
 * made a search-based mapping impossible to save.
 *
 * The pair is still required in practice: the request validation insists on one or
 * the other, so a mapping that identifies nothing cannot be created.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_product_overrides', function (Blueprint $table) {
            $table->string('g2g_product_id', 191)->nullable()->change();
        });
    }

    public function down(): void
    {
        $searchOnly = \DB::table('marketplace_product_overrides')->whereNull('g2g_product_id')->count();

        if ($searchOnly > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$searchOnly} mapping(s) match by search and have no product id. "
                .'Removing the ability to store them would lose those mappings.'
            );
        }

        Schema::table('marketplace_product_overrides', function (Blueprint $table) {
            $table->string('g2g_product_id', 191)->nullable(false)->change();
        });
    }
};
