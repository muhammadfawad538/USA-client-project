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
        Schema::create('g2g_stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_id')->unique();
            $table->string('store_name')->nullable();
            $table->string('member_since')->nullable();
            $table->string('successful_delivery')->default('100%');
            $table->integer('followers')->default(0); 
            $table->integer('following')->default(0); 
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('g2g_stores');
    }
};