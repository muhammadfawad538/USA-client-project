<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storefront support: tickets, and the replies on them.
 *
 * The client asked for support staff to work in "an authorized and limited access
 * environment" — able to handle queries, refunds and replacements without seeing
 * supplier credentials, pricing or listings. That is a role on the staff table plus a
 * screen scoped to these records, rather than a second application.
 *
 * Tickets belong to a customer, not to an order, because the first thing someone
 * writes in is often "I have not received my key" before anyone knows which order
 * they mean. An order can be attached once it is identified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // Attached once known, so a ticket can be opened before it is identified.
            $table->string('marketplace', 16)->nullable();
            $table->string('order_reference', 191)->nullable();

            $table->string('subject', 191);
            $table->string('category', 32)->default('question');
            $table->string('status', 20)->default('open');

            // Who is dealing with it. Nullable, because an unassigned queue is a real
            // state rather than something to hide.
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('support_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();

            // Exactly one of these is set. A message is from the customer or from
            // staff, and knowing which is what decides whether it is shown as theirs.
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->text('body');

            /*
             * Notes staff leave for each other, never shown to the customer.
             *
             * Kept on the same thread rather than in a separate table so the order of
             * events survives: a note written between two replies belongs between
             * them, not in a parallel list nobody reads alongside.
             */
            $table->boolean('is_internal')->default(false);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_messages');
        Schema::dropIfExists('support_tickets');
    }
};
