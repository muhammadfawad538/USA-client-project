<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings can now hold credentials, encrypted.
 *
 * The client asked on 21 Aug to rotate every API key and secret from the dashboard
 * rather than needing a developer and a deployment. That means supplier credentials
 * living in the database instead of only in `.env`.
 *
 * They are encrypted at rest rather than stored plainly. A credential in a database
 * row is reachable by anything holding the database password, and this project has
 * already had its `.env` served publicly once — the same mistake with the settings
 * table would hand over every supplier account at once.
 *
 * `value` becomes TEXT because ciphertext is substantially longer than the key it
 * protects, and a truncated ciphertext is unrecoverable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->boolean('is_encrypted')->default(false)->after('value');
        });

        Schema::table('settings', function (Blueprint $table) {
            $table->text('value')->nullable()->change();
        });
    }

    public function down(): void
    {
        $encrypted = \DB::table('settings')->where('is_encrypted', true)->count();

        if ($encrypted > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$encrypted} setting(s) are stored encrypted and would become "
                .'unreadable ciphertext. Decrypt or clear them first.'
            );
        }

        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn('is_encrypted');
        });
    }
};
