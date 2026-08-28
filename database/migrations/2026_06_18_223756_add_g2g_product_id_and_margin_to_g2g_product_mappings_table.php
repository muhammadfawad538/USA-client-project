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
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            // product_id ની બાજુમાં g2g_product_id ઉમેરાશે
            $table->string('g2g_product_id')->nullable()->after('product_id');
            
            // g2g_category_id ની બાજુમાં profit_margin ઉમેરાશે (ડિફોલ્ટ ૧૫% પ્રોફિટ સેટ કર્યો છે)
            $table->decimal('profit_margin', 5, 2)->default(15.00)->after('g2g_category_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            $table->dropColumn(['g2g_product_id', 'profit_margin']);
        });
    }
};