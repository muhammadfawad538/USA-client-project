<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class G2GCategory extends Model
{
    protected $table = 'g2g_categories';

    protected $fillable = [
        'category_id',
        'service_id',
        'category_name',
        'parent_id'
    ];

    /**
     * Get the service that owns the category.
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(G2GService::class, 'service_id', 'service_id');
    }

    /**
     * Get sub-categories nested under this category.
     */
    public function subCategories(): HasMany
    {
        return $this->hasMany(G2GCategory::class, 'parent_id', 'category_id');
    }

    /**
     * Get the parent category of this sub-category.
     */
    public function parentCategory(): BelongsTo
    {
        return $this->belongsTo(G2GCategory::class, 'parent_id', 'category_id');
    }
}