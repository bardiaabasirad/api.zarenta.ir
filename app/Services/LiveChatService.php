<?php

namespace App\Services;

use App\Constants\LiveChatStatus;
use App\Events\LiveChatConversationUpdated;
use App\Events\LiveChatMessageCreated;
use App\Events\LiveChatOperatorsUpdated;
use App\Events\SidebarUpdate;
use App\Models\Admin;
use App\Models\LiveChatConversation;
use App\Models\LiveChatMessage;
use App\Models\LiveChatVisitor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Laravel\Facades\Image;
use LogicException;

class LiveChatService
{
    public const OPERATORS_CACHE_KEY = 'live_chat.available_operators';

    public function createVisitor(string $source, ?string $name = null, ?string $phone = null, array $meta = []): array
    {
        $plainToken = Str::random(64);

        $visitor = LiveChatVisitor::query()->create([
            'uuid' => (string) Str::uuid(),
            'token_hash' => hash('sha256', $plainToken),
            'name' => $name,
            'phone' => $phone,
            'source' => $source,
            'meta' => $meta ?: null,
            'last_seen_at' => now(),
        ]);

        return [
            'visitor' => $visitor,
            'token' => $plainToken,
        ];
    }

    public function resolveVisitorByToken(string $token): ?LiveChatVisitor
    {
        if ($token === '') {
            return null;
        }

        return LiveChatVisitor::query()
            ->where('token_hash', hash('sha256', $token))
            ->first();
    }

    public function updateVisitorProfile(LiveChatVisitor $visitor, ?string $name = null, ?string $phone = null): LiveChatVisitor
    {
        $updates = ['last_seen_at' => now()];

        if ($name !== null && $name !== '') {
            $updates['name'] = $name;
        }
        if ($phone !== null && $phone !== '') {
            $updates['phone'] = $phone;
        }

        $visitor->update($updates);

        return $visitor->fresh();
    }

    public function findOrCreateOpenConversation(
        LiveChatVisitor $visitor,
        string $source,
        ?Model $participant = null,
    ): LiveChatConversation {
        $query = LiveChatConversation::query()
            ->where('visitor_id', $visitor->id)
            ->whereIn('status', LiveChatStatus::openStatuses())
            ->orderByDesc('id');

        $conversation = $query->first();

        if ($conversation) {
            if ($participant && !$conversation->participant_id) {
                $conversation->update([
                    'participant_type' => $participant->getMorphClass(),
                    'participant_id' => $participant->getKey(),
                ]);
            }

            return $conversation->fresh([
                'visitor',
                'assignedAdmin:id,full_name,avatar',
                'messages',
            ]);
        }

        return DB::transaction(function () use ($visitor, $source, $participant) {
            $conversation = LiveChatConversation::query()->create([
                'code' => $this->generateCode(),
                'source' => $source,
                'visitor_id' => $visitor->id,
                'participant_type' => $participant?->getMorphClass(),
                'participant_id' => $participant?->getKey(),
                'status' => LiveChatStatus::OPEN,
                'last_message_at' => null,
            ]);

            $this->storeSystemMessage($conversation, 'گفتگو شروع شد. اپراتورها به‌زودی پاسخ می‌دهند.');

            $conversation = $conversation->fresh([
                'visitor',
                'assignedAdmin:id,full_name,avatar',
                'messages',
            ]);

            event(new LiveChatConversationUpdated($conversation, 'created'));

            return $conversation;
        });
    }

    public function sendMessage(
        LiveChatConversation $conversation,
        Model|LiveChatVisitor $sender,
        ?string $body = null,
        ?UploadedFile $image = null,
    ): LiveChatMessage {
        if ($conversation->isClosed()) {
            throw new LogicException('این گفتگو بسته شده و امکان ارسال پیام وجود ندارد.');
        }

        $body = $body !== null ? trim($body) : null;
        if (($body === null || $body === '') && !$image) {
            throw new LogicException('متن پیام یا تصویر الزامی است.');
        }

        return DB::transaction(function () use ($conversation, $sender, $body, $image) {
            $type = $image ? 'image' : 'text';
            $imagePath = $image ? $this->compressAndStoreImage($image) : null;

            $senderType = $sender instanceof LiveChatVisitor
                ? 'live_chat_visitor'
                : $sender->getMorphClass();

            $senderId = $sender instanceof LiveChatVisitor
                ? $sender->id
                : $sender->getKey();

            $message = LiveChatMessage::query()->create([
                'live_chat_conversation_id' => $conversation->id,
                'type' => $type,
                'body' => $body,
                'image_path' => $imagePath,
                'sender_type' => $senderType,
                'sender_id' => $senderId,
            ]);

            $updates = [
                'last_message_at' => $message->created_at ?? now(),
                'status' => LiveChatStatus::OPEN,
            ];

            if ($sender instanceof Admin) {
                $updates['unread_visitor_count'] = (int) $conversation->unread_visitor_count + 1;
                $updates['unread_admin_count'] = 0;
                if (!$conversation->assigned_admin_id) {
                    $updates['assigned_admin_id'] = $sender->id;
                }
            } else {
                $updates['unread_admin_count'] = (int) $conversation->unread_admin_count + 1;
                $updates['unread_visitor_count'] = 0;
            }

            $conversation->update($updates);

            $message->load('sender');
            $conversation = $conversation->fresh([
                'visitor',
                'assignedAdmin:id,full_name,avatar',
            ]);

            event(new LiveChatMessageCreated($message, $conversation));
            event(new LiveChatConversationUpdated($conversation, 'message'));
            $this->broadcastUnreadBadge($sender instanceof Admin ? 'none' : 'created');

            return $message;
        });
    }

    public function closeConversation(LiveChatConversation $conversation, ?Admin $admin = null): LiveChatConversation
    {
        if ($conversation->isClosed()) {
            throw new LogicException('این گفتگو قبلاً بسته شده است.');
        }

        $conversation->update([
            'status' => LiveChatStatus::CLOSED,
            'closed_at' => now(),
            'assigned_admin_id' => $conversation->assigned_admin_id ?: $admin?->id,
        ]);

        $this->storeSystemMessage($conversation, 'گفتگو بسته شد.');

        $conversation = $conversation->fresh([
            'visitor',
            'assignedAdmin:id,full_name,avatar',
            'messages',
        ]);

        event(new LiveChatConversationUpdated($conversation, 'closed'));
        $this->broadcastUnreadBadge();

        return $conversation;
    }

    public function deleteConversation(LiveChatConversation $conversation, bool $broadcastBadge = true): void
    {
        DB::transaction(function () use ($conversation) {
            $conversation->loadMissing([
                'visitor',
                'assignedAdmin:id,full_name,avatar',
                'messages',
            ]);

            $imagePaths = $conversation->messages
                ->pluck('image_path')
                ->filter()
                ->values()
                ->all();

            $visitorId = (int) $conversation->visitor_id;
            $conversationId = (int) $conversation->id;

            event(new LiveChatConversationUpdated($conversation, 'deleted'));

            LiveChatMessage::query()
                ->where('live_chat_conversation_id', $conversationId)
                ->delete();

            $conversation->delete();

            if (
                $visitorId
                && !LiveChatConversation::query()->where('visitor_id', $visitorId)->exists()
            ) {
                LiveChatVisitor::query()->where('id', $visitorId)->delete();
            }

            foreach ($imagePaths as $path) {
                if (is_string($path) && $path !== '' && Storage::exists($path)) {
                    Storage::delete($path);
                }
            }
        });

        if ($broadcastBadge) {
            $this->broadcastUnreadBadge();
        }
    }

    /**
     * حذف گفتگوهایی که از آخرین پیام‌شان بیش از $days روز گذشته است.
     * اگر last_message_at خالی باشد از created_at استفاده می‌شود.
     */
    public function purgeStaleConversations(int $days = 7): int
    {
        $cutoff = now()->subDays($days);
        $deleted = 0;

        do {
            $conversations = LiveChatConversation::query()
                ->where(function ($q) use ($cutoff) {
                    $q->where('last_message_at', '<=', $cutoff)
                        ->orWhere(function ($inner) use ($cutoff) {
                            $inner->whereNull('last_message_at')
                                ->where('created_at', '<=', $cutoff);
                        });
                })
                ->orderBy('id')
                ->limit(50)
                ->get();

            foreach ($conversations as $conversation) {
                $this->deleteConversation($conversation, broadcastBadge: false);
                $deleted++;
            }
        } while ($conversations->isNotEmpty());

        if ($deleted > 0) {
            $this->broadcastUnreadBadge();
        }

        return $deleted;
    }

    public function markReadByVisitor(LiveChatConversation $conversation): void
    {
        $conversation->update(['unread_visitor_count' => 0]);
        LiveChatMessage::query()
            ->where('live_chat_conversation_id', $conversation->id)
            ->where('sender_type', 'admin')
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    public function markReadByAdmin(LiveChatConversation $conversation): void
    {
        $hadUnread = (int) $conversation->unread_admin_count > 0;

        $conversation->update(['unread_admin_count' => 0]);
        LiveChatMessage::query()
            ->where('live_chat_conversation_id', $conversation->id)
            ->where('sender_type', '!=', 'admin')
            ->where('sender_type', '!=', 'system')
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        if ($hadUnread) {
            $this->broadcastUnreadBadge();
        }
    }

    public function setOperatorAvailability(Admin $admin, bool $available): Admin
    {
        $admin->update([
            'live_chat_available' => $available,
            'live_chat_available_at' => $available ? now() : null,
        ]);

        $this->refreshOperatorsCache(forceBroadcast: true);

        return $admin->fresh();
    }

    public function touchOperatorAvailability(Admin $admin): void
    {
        if (!$admin->live_chat_available) {
            return;
        }

        $admin->update(['live_chat_available_at' => now()]);
        // Broadcast only when stale operators drop out of the live list.
        $this->refreshOperatorsCache();
    }

    public function availableOperators(): array
    {
        return Cache::remember(self::OPERATORS_CACHE_KEY, 30, function () {
            return $this->queryAvailableOperators();
        });
    }

    /**
     * @return array<int, array{id:int, full_name:string, avatar:?string}>
     */
    public function refreshOperatorsCache(bool $forceBroadcast = false): array
    {
        $previousIds = collect(Cache::get(self::OPERATORS_CACHE_KEY, []))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        // Expire stale heartbeats (90s)
        $expired = Admin::query()
            ->where('live_chat_available', true)
            ->where(function ($q) {
                $q->whereNull('live_chat_available_at')
                    ->orWhere('live_chat_available_at', '<', now()->subSeconds(90));
            })
            ->update([
                'live_chat_available' => false,
                'live_chat_available_at' => null,
            ]);

        Cache::forget(self::OPERATORS_CACHE_KEY);
        $operators = $this->queryAvailableOperators();
        Cache::put(self::OPERATORS_CACHE_KEY, $operators, 30);

        $nextIds = collect($operators)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        if ($forceBroadcast || $expired > 0 || $previousIds !== $nextIds) {
            event(new LiveChatOperatorsUpdated($operators));
        }

        return $operators;
    }

    public function assertVisitorOwns(LiveChatConversation $conversation, LiveChatVisitor $visitor): void
    {
        if ((int) $conversation->visitor_id !== (int) $visitor->id) {
            abort(403, 'دسترسی به این گفتگو ندارید.');
        }
    }

    public function compressAndStoreImage(UploadedFile $file): string
    {
        $directory = 'live-chat/' . now()->format('Y/m');
        $filename = Str::uuid()->toString() . '.webp';
        $path = $directory . '/' . $filename;

        $image = Image::read($file->getRealPath());
        $image->scaleDown(1600, 1600);

        $encoded = $image->toWebp(quality: 78);
        Storage::put($path, (string) $encoded);

        return $path;
    }

    public function transformConversation(LiveChatConversation $conversation, bool $withMessages = true): array
    {
        $conversation->loadMissing([
            'visitor',
            'assignedAdmin:id,full_name,avatar',
            'participant',
        ]);

        if ($withMessages) {
            $conversation->loadMissing(['messages']);
        }

        $data = [
            'id' => $conversation->id,
            'code' => $conversation->code,
            'source' => $conversation->source,
            'status' => $conversation->status,
            'last_message_at' => $conversation->last_message_at,
            'unread_admin_count' => $conversation->unread_admin_count,
            'unread_visitor_count' => $conversation->unread_visitor_count,
            'closed_at' => $conversation->closed_at,
            'created_at' => $conversation->created_at,
            'visitor' => $conversation->visitor ? [
                'id' => $conversation->visitor->id,
                'uuid' => $conversation->visitor->uuid,
                'name' => $conversation->visitor->displayName(),
                'phone' => $conversation->visitor->phone,
                'source' => $conversation->visitor->source,
            ] : null,
            'assigned_admin' => $conversation->assignedAdmin ? [
                'id' => $conversation->assignedAdmin->id,
                'full_name' => $conversation->assignedAdmin->full_name,
                'avatar' => $conversation->assignedAdmin->avatar,
            ] : null,
            'participant' => $this->transformParticipant($conversation),
            'last_message' => null,
        ];

        if ($withMessages) {
            $data['messages'] = $conversation->messages->map(fn ($m) => $this->transformMessage($m))->values();
            $data['last_message'] = $conversation->messages->last()
                ? $this->transformMessage($conversation->messages->last())
                : null;
        } else {
            $last = $conversation->messages()->latest('id')->first();
            $data['last_message'] = $last ? $this->transformMessage($last) : null;
        }

        return $data;
    }

    public function transformMessage(LiveChatMessage $message): array
    {
        if ($message->sender_type !== 'system' && $message->sender_id) {
            $message->loadMissing('sender');
        }

        $senderName = match ($message->sender_type) {
            'admin' => $message->sender->full_name ?? 'اپراتور',
            'user' => $message->sender->full_name ?? $message->sender->name ?? 'کاربر',
            'metal_trader' => $message->sender->name ?? 'تریدر',
            'live_chat_visitor' => $message->sender instanceof LiveChatVisitor
                ? $message->sender->displayName()
                : 'مهمان',
            'system' => 'سیستم',
            default => 'کاربر',
        };

        $senderAvatar = null;
        if ($message->sender_type === 'admin') {
            $senderAvatar = $message->sender->avatar ?? null;
        } elseif (in_array($message->sender_type, ['user', 'metal_trader'], true)) {
            $senderAvatar = $message->sender->avatar ?? null;
        }

        return [
            'id' => $message->id,
            'type' => $message->type,
            'body' => $message->body,
            'image_path' => $message->image_path,
            'sender_type' => $message->sender_type,
            'sender_id' => $message->sender_id,
            'sender_name' => $senderName,
            'sender_avatar' => $senderAvatar,
            'read_at' => $message->read_at,
            'created_at' => $message->created_at,
        ];
    }

    private function transformParticipant(LiveChatConversation $conversation): ?array
    {
        if (!$conversation->participant_type || !$conversation->participant) {
            return null;
        }

        $p = $conversation->participant;

        return [
            'type' => $conversation->participant_type,
            'id' => $conversation->participant_id,
            'name' => $p->full_name ?? $p->name ?? null,
            'phone' => $p->phone ?? null,
            'avatar' => $p->avatar ?? null,
        ];
    }

    private function storeSystemMessage(LiveChatConversation $conversation, string $body): LiveChatMessage
    {
        return LiveChatMessage::query()->create([
            'live_chat_conversation_id' => $conversation->id,
            'type' => 'system',
            'body' => $body,
            'sender_type' => 'system',
            'sender_id' => null,
        ]);
    }

    private function broadcastUnreadBadge(string $sound = 'none'): void
    {
        SidebarUpdate::dispatch('live_chat', $sound);
    }

    private function generateCode(): string
    {
        do {
            $code = 'LC-' . strtoupper(Str::random(8));
        } while (LiveChatConversation::query()->where('code', $code)->exists());

        return $code;
    }

    private function queryAvailableOperators(): array
    {
        return Admin::query()
            ->where('live_chat_available', true)
            ->where('live_chat_available_at', '>=', now()->subSeconds(90))
            ->where('status', 'active')
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'avatar'])
            ->map(fn (Admin $admin) => [
                'id' => $admin->id,
                'full_name' => $admin->full_name,
                'avatar' => $admin->avatar,
            ])
            ->values()
            ->all();
    }
}
