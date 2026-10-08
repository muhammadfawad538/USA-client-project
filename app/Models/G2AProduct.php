<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row from G2A's own seller-facing product catalogue (GET /v1/products),
 * cached locally by ProcessG2AProductsSync -- the G2A equivalent of
 * G2GProduct. Intentionally has no matching/resolution logic of its own;
 * this model is just the cache. Automatic matching is a separate, later
 * piece of work.
 */
class G2AProduct extends Model
{
    protected $table = 'g2a_products';

    protected $fillable = [
        'product_id',
        'name',
        'region',
        'platform',
        'publisher',
        'qty',
        'categories',
    ];

    protected $casts = [
        'qty'        => 'integer',
        'categories' => 'array',
    ];
}
