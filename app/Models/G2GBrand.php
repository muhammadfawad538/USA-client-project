<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class G2GBrand extends Model
{
    protected $table = 'g2g_brands';

    protected $fillable = [
        'service_id',
        'brand_id',
        'brand_name'
    ];

    public function service()
    {
        return $this->belongsTo(
            G2GService::class,
            'service_id',
            'service_id'
        );
    }
}