<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a purchased card was sent to, when it was bought as a gift.
 *
 * Nullable, because most existing issuance (subscription-perk claims) has no
 * recipient at all — the card just lands on the claiming customer's own account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gift_cards', function (Blueprint $table) {
            $table->string('recipient_name', 120)->nullable()->after('claimed_by');
            $table->string('recipient_email', 191)->nullable()->after('recipient_name');
            $table->string('gift_message', 500)->nullable()->after('recipient_email');
        });
    }

    public function down(): void
    {
        Schema::table('gift_cards', function (Blueprint $table) {
            $table->dropColumn(['recipient_name', 'recipient_email', 'gift_message']);
        });
    }
};
