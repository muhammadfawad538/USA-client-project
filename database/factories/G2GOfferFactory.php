<?php

namespace Database\Factories;

use App\Models\G2GOffer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class G2GOfferFactory extends Factory
{
    protected $model = G2GOffer::class;

    public function definition()
    {
        return [
            'marketplace' => 'g2g',
            'offer_id' => 'offer-' . Str::uuid(),
            'offer_title' => 'Offer ' . $this->faker->word,
            'seller_id' => 'seller-1',
            'product_id' => 'g2g-product-1',
            'service_id' => 'svc-1',
            'brand_id' => 'brand-1',
            'region_id' => 'region-1',
            'offer_title' => $this->faker->sentence,
            'description' => $this->faker->sentence,
            'status' => 'active',
            'currency' => 'USD',
            'unit_price' => 10.00,
            'min_qty' => 1,
            'available_qty' => 5,
            'api_qty' => 5,
            'low_stock_alert_qty' => 2,
            'offer_attributes' => [],
            'wholesale_details' => [],
            'other_pricing' => [],
            'other_wholesale_details' => [],
            'sales_territory_settings' => [],
            'delivery_method_ids' => [],
            'delivery_speed' => 'instant',
            'code_label' => '',
            'api_created_at' => now(),
            'api_updated_at' => now(),
        ];
    }
}