<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LiveChatOperatorsUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public array $operators)
    {
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('live-chat.operators'),
        ];
    }

    public function broadcastWith(): array
    {
        return [
            'operators' => $this->operators,
            'count' => count($this->operators),
        ];
    }

    public function broadcastAs(): string
    {
        return 'operators.updated';
    }
}
