<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            $table->string('g2g_product_id', 255)->nullable()->change();
        });
        
        Schema::table('g2g_product_attribute_relations', function (Blueprint $table) {
            $table->string('attribute_group_id', 255)->change();
            $table->string('attribute_id', 255)->change();
        });
    }

    public function down(): void
    {
        // Reverse if necessary
    }
};