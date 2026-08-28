<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One slide in a rotating banner.
 *
 * Runs in a window like a promotion does, and for the same reason: a banner still
 * advertising last week's offer promises something we will not honour.
 */
class StoreBanner extends Model
{
    public const PLACEMENT_TOP = 'top';
    public const PLACEMENT_GIFT_CARDS = 'gift_cards';

    public const PLACEMENTS = [
        self::PLACEMENT_TOP        => 'Top of the shop',
        self::PLACEMENT_GIFT_CARDS => 'Gift card shelves',
    ];

    protected $fillable = [
        'placement', 'headline', 'subhead', 'image_url', 'link_url', 'link_label',
        'sort_order', 'is_active', 'starts_at', 'ends_at',
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'sort_order' => 'integer',
        'starts_at'  => 'datetime',
        'ends_at'    => 'datetime',
    ];

    /** Switched on, started, and not finished. */
    public function scopeRunning(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function scopeFor(Builder $query, string $placement): Builder
    {
        return $query->where('placement', $placement);
    }

    public function hasEnded(): bool
    {
        return $this->ends_at !== null && $this->ends_at->isPast();
    }
}
