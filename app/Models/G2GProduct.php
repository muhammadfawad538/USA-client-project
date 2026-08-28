<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class G2GProduct extends Model
{
    protected $table = 'g2g_products';

    protected $fillable = [
        'product_id',
        'service_id',
        'brand_id',
        'category_id',
        'product_name',
        'service_name',
        'brand_name',
        'region_name',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(G2GBrand::class, 'brand_id', 'brand_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(G2GService::class, 'service_id', 'service_id');
    }
}