<?php

namespace App\Http\Controllers\api\v1\admin;

use App\Constants\LiveChatStatus;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\LiveChatConversation;
use App\Services\LiveChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use LogicException;

class LiveChatController extends Controller
{
    public function __construct(private readonly LiveChatService $liveChat)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $admin = $this->requirePermission();

        $items = LiveChatConversation::query()
            ->with([
                'visitor',
                'assignedAdmin:id,full_name,avatar',
                'participant',
            ])
            ->withMax('messages as last_message_id', 'id')
            ->when($request->filled('status') && $request->input('status') !== 'all', function ($q) use ($request) {
                $q->where('status', $request->input('status'));
            })
            ->when($request->filled('source') && $request->input('source') !== 'all', function ($q) use ($request) {
                $q->where('source', $request->input('source'));
            })
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%' . $request->input('q') . '%';
                $q->where(function ($inner) use ($term) {
                    $inner->where('code', 'like', $term)
                        ->orWhereHas('visitor', function ($v) use ($term) {
                            $v->where('name', 'like', $term)->orWhere('phone', 'like', $term);
                        });
                });
            })
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate($request->input('count') ?? 20);

        $items->getCollection()->transform(function (LiveChatConversation $conversation) {
            return $this->liveChat->transformConversation($conversation, false);
        });

        return response()->json(['data' => $items]);
    }

    public function show(LiveChatConversation $conversation): JsonResponse
    {
        $this->requirePermission();
        $this->liveChat->markReadByAdmin($conversation);

        return response()->json([
            'data' => $this->liveChat->transformConversation(
                $conversation->fresh(['messages', 'visitor', 'assignedAdmin', 'participant'])
            ),
        ]);
    }

    public function reply(Request $request, LiveChatConversation $conversation): JsonResponse
    {
        $admin = $this->requirePermission();

        $data = $request->validate([
            'body' => 'nullable|string|max:5000',
            'image' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:2048',
        ], [
            'image.max' => 'حجم تصویر نباید بیشتر از ۲ مگابایت باشد.',
            'image.mimes' => 'فرمت تصویر باید jpg، png یا webp باشد.',
        ]);

        if (empty($data['body']) && !$request->hasFile('image')) {
            return response()->json(['message' => 'متن پیام یا تصویر الزامی است.'], 422);
        }

        try {
            $message = $this->liveChat->sendMessage(
                conversation: $conversation,
                sender: $admin,
                body: $data['body'] ?? null,
                image: $request->file('image'),
            );
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'پیام ارسال شد.',
            'data' => $this->liveChat->transformMessage($message),
        ], 201);
    }

    public function close(LiveChatConversation $conversation): JsonResponse
    {
        $admin = $this->requirePermission();

        try {
            $updated = $this->liveChat->closeConversation($conversation, $admin);
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'گفتگو بسته شد.',
            'data' => $this->liveChat->transformConversation($updated),
        ]);
    }

    public function destroy(LiveChatConversation $conversation): JsonResponse
    {
        $this->requirePermission();

        $this->liveChat->deleteConversation($conversation);

        return response()->json([
            'message' => 'گفتگو حذف شد.',
        ]);
    }

    public function assign(Request $request, LiveChatConversation $conversation): JsonResponse
    {
        $admin = $this->requirePermission();

        if ($conversation->isClosed()) {
            return response()->json(['message' => 'گفتگوی بسته قابل ارجاع نیست.'], 422);
        }

        $conversation->update([
            'assigned_admin_id' => $admin->id,
            'status' => LiveChatStatus::OPEN,
        ]);

        return response()->json([
            'message' => 'گفتگو به شما ارجاع شد.',
            'data' => $this->liveChat->transformConversation(
                $conversation->fresh(['visitor', 'assignedAdmin', 'participant']),
                false
            ),
        ]);
    }

    public function availability(Request $request): JsonResponse
    {
        $admin = $this->requirePermission();

        $data = $request->validate([
            'available' => 'required|boolean',
        ]);

        $admin = $this->liveChat->setOperatorAvailability($admin, (bool) $data['available']);

        return response()->json([
            'message' => $admin->live_chat_available
                ? 'وضعیت شما آنلاین شد.'
                : 'وضعیت شما آفلاین شد.',
            'data' => [
                'available' => (bool) $admin->live_chat_available,
                'operators' => $this->liveChat->availableOperators(),
            ],
        ]);
    }

    public function heartbeat(): JsonResponse
    {
        $admin = $this->requirePermission();
        $this->liveChat->touchOperatorAvailability($admin);

        return response()->json([
            'data' => [
                'available' => (bool) $admin->fresh()->live_chat_available,
                'operators' => $this->liveChat->availableOperators(),
            ],
        ]);
    }

    public function unreadCount(): JsonResponse
    {
        $this->requirePermission();

        $count = LiveChatConversation::query()
            ->whereIn('status', LiveChatStatus::openStatuses())
            ->sum('unread_admin_count');

        return response()->json(['data' => ['count' => (int) $count]]);
    }

    private function requirePermission(): Admin
    {
        /** @var Admin|null $admin */
        $admin = Auth::guard('admin-api')->user();

        if (!$admin || !$admin->isAbleTo('manage-live-chat')) {
            abort(403, 'دسترسی ندارید.');
        }

        return $admin;
    }
}
