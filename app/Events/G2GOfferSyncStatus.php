<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class G2GOfferSyncStatus implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $status;
    public string $message;

    public function __construct(array $payload)
    {
        $this->status = $payload['status'] ?? 'running';
        $this->message = $payload['message'] ?? '';
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('g2g-sync-channel')
        ];
    }

    public function broadcastAs(): string
    {
        return 'G2GOfferSyncStatus';
    }
}