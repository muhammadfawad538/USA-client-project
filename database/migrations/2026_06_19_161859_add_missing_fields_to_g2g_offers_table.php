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
        Schema::table('g2g_offers', function (Blueprint $blueprint) {
            if (!Schema::hasColumn('g2g_offers', 'description')) {
                $blueprint->text('description')->nullable()->after('offer_title');
            }

            $blueprint->string('offer_type')->nullable()->after('seller_id');
            $blueprint->json('delivery_type')->nullable()->after('offer_type');
            
            $blueprint->json('other_wholesale_details')->nullable()->after('other_pricing');
            $blueprint->json('sales_territory_settings')->nullable()->after('other_wholesale_details');
            $blueprint->json('delivery_method_ids')->nullable()->after('sales_territory_settings');
            
            $blueprint->string('code_label')->nullable()->after('delivery_speed');
            
            $blueprint->bigInteger('api_created_at')->nullable()->after('code_label');
            $blueprint->bigInteger('api_updated_at')->nullable()->after('api_created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('g2g_offers', function (Blueprint $blueprint) {
            $blueprint->dropColumn([
                'description',
                'offer_type',
                'delivery_type',
                'other_wholesale_details',
                'sales_territory_settings',
                'delivery_method_ids',
                'code_label',
                'api_created_at',
                'api_updated_at'
            ]);
        });
    }
};