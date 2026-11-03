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
        Schema::table('invoices', function (Blueprint $table) {
            // Item 1: needs_review flag for cancelled/refunded orders
            $table->boolean('needs_review')->default(false)->after('status');
            $table->string('review_reason', 64)->nullable()->after('needs_review');

            // Item 3: marketplace fee and rate (nullable, never 0)
            $table->decimal('marketplace_fee', 14, 4)->nullable()->after('amount');
            $table->decimal('fee_rate', 8, 4)->nullable()->after('marketplace_fee');

            // net_payout: computed later if needed, nullable for now
            $table->decimal('net_payout', 14, 4)->nullable()->after('fee_rate');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn([
                'needs_review',
                'review_reason',
                'marketplace_fee',
                'fee_rate',
                'net_payout',
            ]);
        });
    }
};