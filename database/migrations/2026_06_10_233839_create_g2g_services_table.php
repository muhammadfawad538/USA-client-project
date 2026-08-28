<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('g2g_services', function (Blueprint $table) {
            $table->id();
            $table->string('service_id', 191)->unique();
            $table->string('service_name');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_services');
    }
};