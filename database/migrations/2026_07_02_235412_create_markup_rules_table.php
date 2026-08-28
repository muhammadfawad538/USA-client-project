<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('markup_rules', function (Blueprint $table) {
            $table->id();
            $table->decimal('min_discount', 5, 2)->comment('Starting discount percentage');
            $table->decimal('max_discount', 5, 2)->comment('Ending discount percentage');
            $table->decimal('markup_percentage', 5, 2)->comment('Profit margin to apply');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('markup_rules');
    }
};