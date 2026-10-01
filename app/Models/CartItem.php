<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line in a basket.
 *
 * Carries the price the shopper was actually shown. A line that stored only a product
 * id would reprice itself whenever a supplier moved, so the basket would disagree with
 * the page it was filled from. The live price is confirmed before payment; this is the
 * promise made at the time.
 */
class CartItem extends Model
{
    protected $fillable = ['cart_id', 'product_id', 'bundle_id', 'quantity', 'unit_price', 'currency'];

    protected $casts = ['unit_price' => 'decimal:2', 'quantity' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** The bundle this line was added as part of, if it was not added on its own. */
    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class);
    }

    public function lineTotal(): float
    {
        return round((float) $this->unit_price * $this->quantity, 2);
    }
}
