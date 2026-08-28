<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class G2GProductAttribute extends Model
{
    protected $table = 'g2g_product_attributes';

    protected $fillable = ['attribute_id', 'attribute_name'];
}