<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The buyer thank-you message is out of scope.
 *
 * Built on 19 Aug to the client's wording, then withdrawn on 21 Aug: G2G does not
 * allow posting into the buyer conversation, so there was never an endpoint to send
 * it to. Nothing was ever delivered — delivery stayed disabled precisely because
 * the endpoint could not be confirmed — so dropping the table loses no history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('buyer_messages');
    }

    public function down(): void
    {
        Schema::create('buyer_messages', function (Blueprint $table) {
            $table->id();
            $table->string('marketplace', 16)->default('g2g');
            $table->string('order_reference', 191);
            $table->text('body');
            $table->string('status', 16)->default('pending')->index();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['marketplace', 'order_reference'], 'buyer_messages_unique_per_order');
        });
    }
};
