<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SingleProductSyncEvent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $productId;
    public string $status;
    public string $message;

    public function __construct(int $productId, string $status, string $message = '')
    {
        $this->productId = $productId;
        $this->status = $status;
        $this->message = $message;
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('g2g-sync-channel'), 
        ];
    }

    public function broadcastAs(): string
    {
        return 'SingleProductSyncStatus';
    }
}