<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator alerts — plan section 12.
 *
 * Alerts are stored rather than only emailed or posted to Slack. Real money moves
 * through this system, and an alert that exists solely as an outbound message is
 * lost the moment mail is misconfigured or a webhook 500s — which is exactly the
 * situation an alert is most likely to be reporting.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('admin_alerts', function (Blueprint $table) {
            $table->id();

            $table->string('type', 64);
            $table->string('severity', 16)->default('warning');
            $table->string('title', 255);
            $table->text('message');
            $table->json('context')->nullable();

            /**
             * Collapses repeats of the same underlying problem.
             *
             * One product being unavailable across every supplier can generate an
             * alert per incoming order. Without this, the one condition that most
             * needs attention is the one that buries the alert list.
             */
            $table->string('dedupe_key', 191);
            $table->unsignedInteger('occurrences')->default(1);

            $table->string('status', 16)->default('open');
            $table->string('acknowledged_by', 191)->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            // An open alert is unique per underlying problem; once resolved, the
            // same problem recurring opens a fresh one rather than reviving history.
            $table->unique(['dedupe_key', 'status'], 'admin_alerts_dedupe_status_unique');
            $table->index(['status', 'severity']);
            $table->index('type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('admin_alerts');
    }
};
