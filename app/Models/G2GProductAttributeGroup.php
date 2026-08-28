<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class G2GProductAttributeGroup extends Model
{
    protected $table = 'g2g_product_attribute_groups';

    protected $fillable = ['attribute_group_id', 'product_id', 'attribute_group_name', 'input_field', 'is_required'];
}