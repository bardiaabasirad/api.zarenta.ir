<?php

namespace App\Events;

use App\Models\LiveChatConversation;
use App\Services\LiveChatService;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LiveChatConversationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public LiveChatConversation $conversation,
        public string $action = 'updated',
    ) {
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('live-chat.' . $this->conversation->id),
            new PrivateChannel('live-chat.inbox'),
        ];
    }

    public function broadcastWith(): array
    {
        /** @var LiveChatService $service */
        $service = app(LiveChatService::class);

        return [
            'action' => $this->action,
            'conversation' => $service->transformConversation($this->conversation, false),
        ];
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }
}
