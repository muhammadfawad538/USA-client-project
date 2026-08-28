<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('g2g_product_attributes', function (Blueprint $table) {
            $table->id();
            $table->string('attribute_id')->unique();
            $table->string('attribute_name'); 
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_product_attributes');
    }
};