<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class G2GStore extends Model
{
    use HasFactory;

    protected $table = 'g2g_stores';

    protected $fillable = [
        'store_id',
        'store_name',
        'member_since',
        'successful_delivery',
        'followers',
        'following'
    ];
}