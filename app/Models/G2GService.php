<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class G2GService extends Model
{
    protected $table = 'g2g_services';

    protected $fillable = [
        'service_id',
        'service_name'
    ];

    /**
     * Get only top-level categories (where parent_id is null).
     */
    public function rootCategories(): HasMany
    {
        return $this->hasMany(G2GCategory::class, 'service_id', 'service_id')->whereNull('parent_id');
    }

    /**
     * Get all categories and sub-categories associated with the service.
     */
    public function categories(): HasMany
    {
        return $this->hasMany(G2GCategory::class, 'service_id', 'service_id');
    }

    /**
     * Get offers for the service.
     */
    public function offers(): HasMany
    {
        return $this->hasMany(G2GOffer::class, 'service_id', 'service_id');
    }
}