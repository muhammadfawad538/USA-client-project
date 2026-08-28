<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_logs', function (Blueprint $table) {
            // Index designed specifically for: where provider = X and entity = Y order by created_at desc
            $table->index(['provider', 'entity', 'created_at'], 'idx_provider_entity_created');
        });
    }

    public function down(): void
    {
        Schema::table('sync_logs', function (Blueprint $table) {
            $table->dropIndex('idx_provider_entity_created');
        });
    }
};