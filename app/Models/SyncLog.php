<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncLog extends Model
{
    protected $fillable = [
        'provider',
        'type',
        'entity',
        'entity_id',

        'reference_slug',
        'reference_name',

        'total_count',
        'created_count',
        'updated_count',
        'skipped_count',
        'failed_count',

        'status',
        'message',

        'payload',

        'started_at',
        'completed_at',
        'stop_requested',
    ];

    protected $casts = [
        'payload' => 'array',
    ];
}