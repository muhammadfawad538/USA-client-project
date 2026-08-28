<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {

            $table->boolean('is_edited')
                ->default(0)
                ->after('api_response');

            $table->boolean('is_uploaded')
                ->default(0)
                ->after('is_edited');

            $table->softDeletes()
                ->after('updated_at');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {

            $table->dropColumn([
                'is_edited',
                'is_uploaded',
            ]);

            $table->dropSoftDeletes();
        });
    }
};