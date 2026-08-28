<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Knowing which products are ready to show, and which need assets sourced.
 *
 * The client on 26 Aug: every product needs high resolution imagery, video and a real
 * description, "even if we have to source them", because a shop where one product is
 * rich and the next is bare reads as unfinished. Tahir's plan is press kits and
 * official trailers, with anything unavailable flagged back to the client to source.
 *
 * That plan needs a list. Suppliers cover perhaps half the catalogue between them, so
 * without somewhere to record what is missing, "source the rest" is a job nobody can
 * start and nobody can finish.
 *
 * Requirements differ by category, at the client's instruction: payment cards and
 * non-gaming gift cards need a cover and a description, not a trailer. So
 * completeness is a computed judgement, not a count of columns.
 *
 * `media_source` records where an asset came from. A publisher press kit and a
 * supplier thumbnail are not the same thing when the brief says 4K, and knowing which
 * is which is what makes an upgrade pass possible later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // ready | partial | missing. Recomputed whenever media changes.
            $table->string('media_status', 12)->default('missing')->after('publisher')->index();

            // What is still needed, in plain words, for whoever is sourcing it.
            $table->string('media_gaps', 191)->nullable()->after('media_status');

            // supplier | press_kit | manual. Which tells us whether it meets the brief.
            $table->string('media_source', 16)->nullable()->after('media_gaps');

            // Set when someone has been asked to source the missing assets, so the
            // same product is not raised twice.
            $table->timestamp('media_flagged_at')->nullable()->after('media_source');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['media_status']);
            $table->dropColumn(['media_status', 'media_gaps', 'media_source', 'media_flagged_at']);
        });
    }
};
