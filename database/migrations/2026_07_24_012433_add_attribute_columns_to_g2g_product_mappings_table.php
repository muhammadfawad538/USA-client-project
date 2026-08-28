<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            if (!Schema::hasColumn('g2g_product_mappings', 'attribute_group_id')) {
                $table->string('attribute_group_id')->nullable()->after('g2g_product_id');
            }
            if (!Schema::hasColumn('g2g_product_mappings', 'attribute_id')) {
                $table->string('attribute_id')->nullable()->after('attribute_group_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            $table->dropColumn(['attribute_group_id', 'attribute_id']);
        });
    }
};