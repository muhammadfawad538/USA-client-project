<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rotating banners across the top of the shop.
 *
 * Kept apart from `promotions`, which is a thin line of text above the header. A
 * banner is a different thing: artwork, a headline, a call to action, and a place in
 * a rotation. Sharing one table would have meant every row carrying half the columns
 * of the other kind.
 *
 * The client's brief on 28 Aug: dynamic rather than the static banners competitors
 * use, and "configured correctly at slow speeds to not be distracting". So the
 * rotation speed is a setting, not a constant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_banners', function (Blueprint $table) {
            $table->id();

            // 'top' across the shop, 'gift_cards' on the gift card shelves.
            $table->string('placement')->default('top')->index();

            $table->string('headline');
            $table->string('subhead')->nullable();
            $table->string('image_url')->nullable();
            $table->string('link_url')->nullable();
            $table->string('link_label')->nullable();

            // Lowest first, so the client controls the order rather than guessing at
            // what "featured" means.
            $table->unsignedInteger('sort_order')->default(0);

            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();

            $table->timestamps();

            $table->index(['placement', 'is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_banners');
    }
};
