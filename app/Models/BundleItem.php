<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product inside a bundle, and how many of it the package includes. */
class BundleItem extends Model
{
    protected $fillable = ['bundle_id', 'product_id', 'quantity'];

    protected $casts = ['quantity' => 'integer'];

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
