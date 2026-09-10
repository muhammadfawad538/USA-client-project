<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Freshdesk agent replies arrive over the webhook with no local `users` row behind
 * them (the agent works in Freshdesk, not our admin panel), so the reply's author
 * name is stored as plain text here rather than through the existing user_id link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_ticket_messages', function (Blueprint $table) {
            $table->string('agent_name', 191)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('support_ticket_messages', function (Blueprint $table) {
            $table->dropColumn('agent_name');
        });
    }
};
