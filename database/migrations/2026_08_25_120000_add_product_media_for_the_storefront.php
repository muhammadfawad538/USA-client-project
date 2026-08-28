<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imagery and copy for the storefront.
 *
 * The catalogue held nothing but names and prices, so every shop page was text on a
 * card. The brand portfolio asks for high resolution covers, several images, a trailer,
 * a full description, redemption instructions and system requirements, and the
 * suppliers already send most of it. We were discarding it at import.
 *
 * Confirmed against each supplier's own specification rather than by guesswork:
 *
 *   Keybin      Open API 1.5.5 ProductWithListingDto: image, image2, image3, video,
 *               description, requirements[], restrictions[], developer, publisher
 *   Zendit      GET /brands/{brand}: brandLogo, brandBigImage, brandGiftImage,
 *               description. The offers endpoint carries none of it, which is why
 *               nothing was being captured.
 *   Reloadly    logoUrls[] on the product, plus brand.logoUrl
 *   Relograde   nothing, so those products stay text-only
 *
 * Images are stored as URLs rather than downloaded. They are the supplier's own CDN
 * assets, they change when a publisher updates artwork, and mirroring fifty thousand
 * of them would mean owning a stale copy of someone else's media library.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('image_url', 1024)->nullable()->after('name');
            $table->json('gallery')->nullable()->after('image_url');
            $table->string('video_url', 1024)->nullable()->after('gallery');
            $table->text('description')->nullable()->after('video_url');
            $table->text('requirements')->nullable()->after('description');
            $table->text('restrictions')->nullable()->after('requirements');
            $table->string('publisher', 191)->nullable()->after('restrictions');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'image_url', 'gallery', 'video_url',
                'description', 'requirements', 'restrictions', 'publisher',
            ]);
        });
    }
};
