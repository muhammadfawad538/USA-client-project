<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderSyncLog extends Model
{
    protected $fillable = [
        'created_count',
        'updated_count',
        'deleted_count',
        'failed_count',
        'status',
        'message',
        'payload',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}