<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Blog posts and storefront promotions, editable without a developer.
 *
 * From the portfolio: "This should headless CMS, editable without writing code. This
 * should be updated weekly, to ensure inactivity does affect user trust." And from
 * 25 Aug: "how will I manage the editable blogs and storefront promotions etc, and
 * New listings. These changes should come from me only."
 *
 * So content is owned by the admin role and nobody else. Support staff answer
 * customers; they do not publish to the public site, and the panel enforces that
 * rather than relying on nobody clicking the wrong thing.
 *
 * Posts carry a publish date rather than only a flag, because the client wants a
 * weekly rhythm and writing three posts on a Sunday to appear across three weeks is
 * how that actually gets done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_posts', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title', 191);
            $table->string('excerpt', 400)->nullable();
            $table->longText('body');
            $table->string('hero_image', 1024)->nullable();

            // draft | published. Scheduling is the publish date, below.
            $table->string('status', 16)->default('draft');
            $table->timestamp('published_at')->nullable();

            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'published_at']);
        });

        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->string('title', 191);
            $table->string('body', 500)->nullable();
            $table->string('link_url', 1024)->nullable();
            $table->string('link_label', 80)->nullable();

            // Where it shows: home banner, or across the whole shop.
            $table->string('placement', 24)->default('home');

            $table->boolean('is_active')->default(false);

            /*
             * A window rather than a switch someone has to remember to turn off.
             * A promotion that ended last week and is still on the front page is worse
             * than no promotion, because it advertises an offer we will not honour.
             */
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotions');
        Schema::dropIfExists('blog_posts');
    }
};
