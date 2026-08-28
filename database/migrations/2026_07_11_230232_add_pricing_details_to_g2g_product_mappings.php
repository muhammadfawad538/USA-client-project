<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            $table->decimal('supplier_cost', 10, 2)->default(0.00)->after('g2g_offer_id');
            $table->string('markup_percentage_stored')->nullable()->after('supplier_cost');
        });
    }

    public function down(): void
    {
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            $table->dropColumn(['supplier_cost', 'markup_percentage_stored']);
        });
    }
};
