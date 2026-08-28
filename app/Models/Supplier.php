<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    protected $fillable = [
        'name',
        'api_url',
        'api_key',
        'api_secret',
        'status'
    ];
}