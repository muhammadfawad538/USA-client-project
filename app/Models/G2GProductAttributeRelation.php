<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class G2GProductAttributeRelation extends Model
{
    protected $table = 'g2g_product_attribute_relations';

    protected $fillable = ['product_id', 'attribute_group_id', 'attribute_id', 'parent_attribute_id'];
}