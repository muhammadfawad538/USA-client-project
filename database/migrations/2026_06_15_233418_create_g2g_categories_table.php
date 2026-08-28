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
        Schema::create('g2g_categories', function (Blueprint $table) {
            $table->id();
            $table->string('category_id')->unique();
            $table->string('service_id');
            $table->string('category_name');
            $table->string('parent_id')->nullable();
            $table->timestamps();
            $table->index('service_id');
            $table->index('parent_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_categories');
    }
};