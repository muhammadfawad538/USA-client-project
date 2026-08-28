<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MarkupRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'label',
        'min_discount',
        'max_discount',
        'markup_percentage',
        // Null on both means the rule applies everywhere. Naming a supplier or a
        // marketplace narrows it, which is how per-supplier markup and independent
        // G2G/G2A pricing work.
        'supplier_key',
        'marketplace',
        'is_active',
    ];

    protected $casts = [
        'min_discount' => 'float',
        'max_discount' => 'float',
        'markup_percentage' => 'float',
        'is_active' => 'boolean',
    ];
}