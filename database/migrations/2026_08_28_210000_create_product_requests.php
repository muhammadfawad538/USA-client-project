<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Things customers asked for that we do not carry.
 *
 * The client's request on 28 Aug: a form in the footer for people to ask about a
 * product. Worth more than it looks. A shopper who cannot find something usually
 * just leaves, and this is the only way we learn what the catalogue is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_requests', function (Blueprint $table) {
            $table->id();

            $table->string('product');
            $table->string('platform')->nullable();
            $table->string('region')->nullable();
            $table->text('notes')->nullable();

            // Optional. Somebody may want to be told when it arrives, or may not.
            $table->string('email')->nullable();

            // new, sourcing, added, declined
            $table->string('status')->default('new')->index();
            $table->text('staff_note')->nullable();

            // Kept so a flood of requests from one place can be seen for what it is.
            $table->string('ip', 45)->nullable();

            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_requests');
    }
};
