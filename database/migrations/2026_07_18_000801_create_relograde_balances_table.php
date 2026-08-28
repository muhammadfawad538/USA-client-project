<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relograde_balances', function (Blueprint $table) {
            $table->id();
            $table->string('currency', 10)->unique(); 
            $table->string('state', 20)->default('sandbox'); 
            $table->decimal('total_amount', 15, 2)->default(0.00);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relograde_balances');
    }
};