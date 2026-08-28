<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A customer asking for something the vault does not carry.
 *
 * The status is the whole point of the record: a request nobody ever looks at is
 * just a contact form. new, then sourcing while somebody chases a supplier, then
 * added or declined.
 */
class ProductRequest extends Model
{
    use HasFactory;

    public const STATUSES = ['new', 'sourcing', 'added', 'declined'];

    protected $fillable = [
        'product', 'platform', 'region', 'notes', 'email', 'status', 'staff_note', 'ip',
    ];

    public function scopeOpen($query)
    {
        return $query->whereIn('status', ['new', 'sourcing']);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'sourcing' => 'Being sourced',
            'added'    => 'Added to the vault',
            'declined' => 'Not going to stock it',
            default    => 'New',
        };
    }
}
