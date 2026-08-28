<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('g2g_product_attribute_groups', function (Blueprint $table) {
            $table->id();
            $table->string('attribute_group_id')->unique();
            $table->string('product_id')->index();
            $table->string('attribute_group_name');
            $table->string('input_field')->default('dropdown');
            $table->boolean('is_required')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_product_attribute_groups');
    }
};