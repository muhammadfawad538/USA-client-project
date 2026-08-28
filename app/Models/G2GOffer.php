<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class G2GOffer extends Model
{
    use HasFactory;

    protected $table = 'marketplace_offers';

    /*
     * Offers belong to a marketplace, not to G2G.
     *
     * The class keeps its name for now because renaming it touches a dozen call
     * sites for no behavioural gain; the table and the column are what matter, and
     * they are already correct for G2A and Eneba.
     */
    protected $attributes = ['marketplace' => 'g2g'];

    protected $fillable = [
        'marketplace',
        'offer_id',
        'seller_id',
        'offer_type',
        'delivery_type',
        'product_id',
        'service_id',
        'brand_id',
        'region_id',
        'offer_title',
        'description',
        'status',
        'currency',
        'unit_price',
        'min_qty',
        'available_qty',
        'api_qty',
        'low_stock_alert_qty',
        'offer_attributes',
        'wholesale_details',
        'other_pricing',
        'other_wholesale_details',
        'sales_territory_settings',
        'delivery_method_ids',
        'delivery_speed',
        'code_label',
        'api_created_at',
        'api_updated_at'
    ];

    protected $casts = [
        'delivery_type' => 'array',
        'offer_attributes' => 'array',
        'wholesale_details' => 'array',
        'other_pricing' => 'array',
        'other_wholesale_details' => 'array',
        'sales_territory_settings' => 'array',
        'delivery_method_ids' => 'array',
        'unit_price' => 'float',
        'min_qty' => 'integer',
        'available_qty' => 'integer',
        'api_qty' => 'integer',
        'low_stock_alert_qty' => 'integer',
        'api_created_at' => 'integer',
        'api_updated_at' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(G2GProduct::class, 'product_id', 'product_id');
    }
    public function brand()
    {
        return $this->belongsTo(G2GBrand::class, 'brand_id', 'brand_id');
    }
    public function service()
    {
        return $this->belongsTo(G2GService::class, 'service_id', 'service_id');
    }
}