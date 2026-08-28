<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A promotional banner on the storefront.
 *
 * Runs in a window rather than until somebody remembers to switch it off. A banner
 * advertising last week's offer is worse than no banner: it promises something we
 * will not honour, and the customer who clicks it is right to be annoyed.
 */
class Promotion extends Model
{
    protected $fillable = [
        'title', 'body', 'link_url', 'link_label', 'placement',
        'is_active', 'starts_at', 'ends_at', 'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at'   => 'datetime',
    ];

    /** Switched on, started, and not finished. */
    public function scopeRunning(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }

    public function hasEnded(): bool
    {
        return $this->ends_at !== null && $this->ends_at->isPast();
    }
}
