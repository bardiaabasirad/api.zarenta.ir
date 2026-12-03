<?php

namespace App\Events;

use App\Models\LiveChatConversation;
use App\Models\LiveChatMessage;
use App\Services\LiveChatService;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LiveChatMessageCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public LiveChatMessage $message,
        public LiveChatConversation $conversation,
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
            'message' => $service->transformMessage($this->message),
            'conversation_id' => $this->conversation->id,
            'conversation' => $service->transformConversation($this->conversation, false),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.created';
    }
}
