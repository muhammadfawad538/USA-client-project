<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A blog post.
 *
 * Published state is a status *and* a date, so the client can write several at once
 * and have them appear across the weeks. A post marked published with a future date
 * is scheduled, not live — which is what makes the weekly rhythm they asked for
 * something that can actually be kept.
 */
class BlogPost extends Model
{
    public const STATUS_DRAFT     = 'draft';
    public const STATUS_PUBLISHED = 'published';

    protected $fillable = [
        'slug', 'title', 'excerpt', 'body', 'hero_image', 'status', 'published_at', 'author_id',
    ];

    protected $casts = ['published_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $post) {
            $post->slug = $post->slug ?: Str::slug($post->title).'-'.Str::lower(Str::random(5));
        });
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** Posts the public may read: published, and not dated in the future. */
    public function scopeLive(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_PUBLISHED)
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()));
    }

    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_PUBLISHED
            && $this->published_at !== null
            && $this->published_at->isFuture();
    }
}
