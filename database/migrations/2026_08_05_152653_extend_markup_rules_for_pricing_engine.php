<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing architecture — plan Phase 2a Step 8, plus the client's tier model.
 *
 * The discount-tier structure already existed and worked. This adds the pieces it
 * was missing:
 *
 *   - a real negative tier, instead of a hardcoded fallback in the job
 *   - per-supplier and per-marketplace rules, so G2G and G2A can price apart
 *   - a margin floor, so nothing is ever listed below a profit the owner sets
 *   - a commission rate, so reported margin is what actually arrives
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('markup_rules', function (Blueprint $table) {
            $table->string('label', 64)->nullable()->after('id');

            // Null means "applies to everything". A row naming a supplier or a
            // marketplace beats the general rule for that supplier/marketplace.
            $table->string('supplier_key', 32)->nullable()->after('label');
            $table->string('marketplace', 16)->nullable()->after('supplier_key');

            $table->index(['supplier_key', 'marketplace']);
        });

        // Name the tiers that already exist so the dashboard can label them.
        DB::table('markup_rules')->where('min_discount', 0)->update(['label' => 'Baseline']);
        DB::table('markup_rules')->where('min_discount', 11)->update(['label' => 'Accelerated']);
        DB::table('markup_rules')->where('min_discount', 21.01)->update(['label' => 'Max Leverage']);

        // The negative tier, as an actual rule.
        //
        // Products where supplier cost exceeds face value produce a negative
        // discount. No rule covered that, so they fell through to a hardcoded 20%
        // in the sync job — which happened to equal the first tier, but would have
        // silently diverged the moment anyone edited it. The client's requirement is
        // that these follow the first rule; now that is what the data says, and it
        // stays visible and editable.
        $firstTierMarkup = DB::table('markup_rules')
            ->whereNull('supplier_key')
            ->orderBy('min_discount')
            ->value('markup_percentage') ?? 20.00;

        $exists = DB::table('markup_rules')->where('min_discount', '<', 0)->exists();

        if (! $exists) {
            DB::table('markup_rules')->insert([
                'label'             => 'Negative',
                'min_discount'      => -100.00,
                'max_discount'      => 0.00,
                'markup_percentage' => $firstTierMarkup,
                'is_active'         => true,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);
        }

        // Pricing controls live in `settings` alongside the other operator-editable
        // values, so they can be changed from the dashboard without a deploy.
        $defaults = [
            // Never list below this profit. Zero keeps current behaviour until the
            // owner chooses a floor.
            'pricing_margin_floor_amount'  => '0',
            'pricing_margin_floor_percent' => '0',

            // Marketplace commission, so reported margin is net rather than gross.
            // Defaults to 0 deliberately: inventing a rate would misstate profit in
            // the other direction. Needs the real G2G figure to be set here.
            'pricing_commission_rate_g2g'  => '0',
            'pricing_commission_rate_g2a'  => '0',

            // 'list' prices negative-tier products normally; 'review' holds them
            // back for a decision. Held back by default — a product bought above
            // face value rarely sells at a marked-up price.
            'pricing_negative_tier_policy' => 'review',
        ];

        foreach ($defaults as $key => $value) {
            $present = DB::table('settings')->where('key', $key)->exists();

            if (! $present) {
                DB::table('settings')->insert([
                    'key'        => $key,
                    'value'      => $value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('markup_rules')->where('label', 'Negative')->delete();

        DB::table('settings')->whereIn('key', [
            'pricing_margin_floor_amount',
            'pricing_margin_floor_percent',
            'pricing_commission_rate_g2g',
            'pricing_commission_rate_g2a',
            'pricing_negative_tier_policy',
        ])->delete();

        Schema::table('markup_rules', function (Blueprint $table) {
            $table->dropIndex(['supplier_key', 'marketplace']);
            $table->dropColumn(['label', 'supplier_key', 'marketplace']);
        });
    }
};
