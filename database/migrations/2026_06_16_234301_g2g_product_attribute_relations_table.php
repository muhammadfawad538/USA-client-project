<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('g2g_product_attribute_relations', function (Blueprint $table) {
            $table->id();
            $table->string('product_id', 100)->index();
            $table->string('attribute_group_id', 50)->index();
            $table->string('attribute_id', 50)->index();
            $table->string('parent_attribute_id', 50)->nullable()->index(); 
            
            $table->timestamps();

            $table->unique(['product_id', 'attribute_group_id', 'attribute_id', 'parent_attribute_id'], 'prod_attr_rel_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_product_attribute_relations');
    }
};