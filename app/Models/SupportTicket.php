<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A customer's support request.
 *
 * Statuses are deliberately few. A queue with nine states is a queue nobody keeps
 * accurate, and the only questions that matter are whether it needs someone, whether
 * it is waiting on the customer, and whether it is done.
 */
class SupportTicket extends Model
{
    public const STATUS_OPEN     = 'open';
    public const STATUS_WAITING  = 'waiting_on_customer';
    public const STATUS_RESOLVED = 'resolved';

    /** What the client named: queries, refunds, replacements. */
    public const CATEGORIES = [
        'question'    => 'Question',
        'not_received' => 'Item not received',
        'faulty'      => 'Faulty or used code',
        'refund'      => 'Refund request',
        'replacement' => 'Replacement request',
    ];

    protected $fillable = [
        'reference', 'customer_id', 'marketplace', 'order_reference',
        'subject', 'category', 'status', 'assigned_to', 'resolved_at',
    ];

    protected $casts = ['resolved_at' => 'datetime'];

    protected static function booted(): void
    {
        // A human-quotable reference, generated once. A customer reading an id out
        // over chat should not be reading a row number.
        static::creating(function (self $ticket) {
            $ticket->reference ??= 'DV-'.strtoupper(Str::random(8));
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class);
    }

    /** What the customer is allowed to read: everything except internal notes. */
    public function visibleMessages(): HasMany
    {
        return $this->messages()->where('is_internal', false);
    }

    public function isResolved(): bool
    {
        return $this->status === self::STATUS_RESOLVED;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_WAITING  => __('Waiting on you'),
            self::STATUS_RESOLVED => __('Resolved'),
            default               => __('Open'),
        };
    }

    /** Whether this ticket's customer holds a subscription tier with priority support. */
    public function isPriority(): bool
    {
        return $this->customer?->hasPrioritySupport() ?? false;
    }
}
