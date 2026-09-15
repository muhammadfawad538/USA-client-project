<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A handful of products sold together at one discounted package price.
 *
 * The package price is a flat decision made when the bundle is put together, not
 * derived from the items — the items can carry any mix of currencies/sourcing, so
 * this model does not attempt to sum them into a "you save X" figure itself.
 */
class Bundle extends Model
{
    protected $fillable = [
        'name', 'slug', 'description', 'price_amount', 'currency',
        'is_active', 'starts_at', 'ends_at',
    ];

    protected $casts = [
        'price_amount' => 'decimal:2',
        'is_active'    => 'boolean',
        'starts_at'    => 'datetime',
        'ends_at'      => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $bundle) {
            if (empty($bundle->slug)) {
                $bundle->slug = static::uniqueSlug(Str::slug($bundle->name));
            }
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(BundleItem::class);
    }

    /** Active, and within its promotional window if it has one. */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }

    public function isRunning(): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->isPast())
            && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    private static function uniqueSlug(string $base): string
    {
        $slug  = $base;
        $count = 1;

        while (static::where('slug', $slug)->exists()) {
            $slug = $base.'-'.++$count;
        }

        return $slug;
    }
}
