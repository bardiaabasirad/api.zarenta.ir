<?php

namespace App\Http\Controllers\api\v1\general;

use App\Http\Controllers\Controller;
use App\Models\LiveChatConversation;
use App\Models\MetalTrader;
use App\Models\User;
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

    public function operators(): JsonResponse
    {
        $this->liveChat->refreshOperatorsCache();
        $operators = $this->liveChat->availableOperators();

        return response()->json([
            'data' => $operators,
            'count' => count($operators),
        ]);
    }

    public function session(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => 'required|in:zarenta,pnl',
            'name' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:20',
            'token' => 'nullable|string|max:128',
        ]);

        $visitor = null;
        $token = $data['token'] ?? $request->header('X-Live-Chat-Token');

        if ($token) {
            $visitor = $this->liveChat->resolveVisitorByToken($token);
        }

        if ($visitor) {
            $visitor = $this->liveChat->updateVisitorProfile(
                $visitor,
                $data['name'] ?? null,
                $data['phone'] ?? null,
            );

            return response()->json([
                'data' => [
                    'visitor' => [
                        'uuid' => $visitor->uuid,
                        'name' => $visitor->displayName(),
                        'phone' => $visitor->phone,
                        'source' => $visitor->source,
                    ],
                    'token' => $token,
                ],
            ]);
        }

        $created = $this->liveChat->createVisitor(
            source: $data['source'],
            name: $data['name'] ?? null,
            phone: $data['phone'] ?? null,
            meta: [
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
            ],
        );

        $visitor = $created['visitor'];

        return response()->json([
            'data' => [
                'visitor' => [
                    'uuid' => $visitor->uuid,
                    'name' => $visitor->displayName(),
                    'phone' => $visitor->phone,
                    'source' => $visitor->source,
                ],
                'token' => $created['token'],
            ],
        ], 201);
    }

    public function conversation(Request $request): JsonResponse
    {
        $visitor = $request->attributes->get('live_chat_visitor');

        if ($request->filled('phone')) {
            $request->merge(['phone' => $this->normalizeMobilePhone((string) $request->input('phone'))]);
        }

        $data = $request->validate([
            'source' => 'required|in:zarenta,pnl',
            'name' => 'required|string|min:2|max:120',
            'phone' => ['required', 'string', 'regex:/^09\d{9}$/'],
        ], [
            'name.required' => 'وارد کردن نام الزامی است.',
            'name.min' => 'نام باید حداقل ۲ حرف باشد.',
            'phone.required' => 'وارد کردن شماره تلفن الزامی است.',
            'phone.regex' => 'شماره موبایل معتبر وارد کنید (مثال: 09123456789).',
        ]);

        $this->liveChat->updateVisitorProfile(
            $visitor,
            $data['name'],
            $data['phone'],
        );

        $participant = $this->resolveOptionalParticipant($request);

        $conversation = $this->liveChat->findOrCreateOpenConversation(
            visitor: $visitor,
            source: $data['source'],
            participant: $participant,
        );

        $this->liveChat->markReadByVisitor($conversation);

        return response()->json([
            'data' => $this->liveChat->transformConversation($conversation->fresh(['messages', 'visitor', 'assignedAdmin'])),
        ]);
    }

    public function show(Request $request, LiveChatConversation $conversation): JsonResponse
    {
        $visitor = $request->attributes->get('live_chat_visitor');
        $this->liveChat->assertVisitorOwns($conversation, $visitor);
        $this->liveChat->markReadByVisitor($conversation);

        return response()->json([
            'data' => $this->liveChat->transformConversation(
                $conversation->fresh(['messages', 'visitor', 'assignedAdmin', 'participant'])
            ),
        ]);
    }

    public function send(Request $request, LiveChatConversation $conversation): JsonResponse
    {
        $visitor = $request->attributes->get('live_chat_visitor');
        $this->liveChat->assertVisitorOwns($conversation, $visitor);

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
                sender: $visitor,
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

    public function close(Request $request, LiveChatConversation $conversation): JsonResponse
    {
        $visitor = $request->attributes->get('live_chat_visitor');
        $this->liveChat->assertVisitorOwns($conversation, $visitor);

        try {
            $updated = $this->liveChat->closeConversation($conversation);
        } catch (LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'گفتگو بسته شد.',
            'data' => $this->liveChat->transformConversation($updated),
        ]);
    }

    public function broadcastAuth(Request $request): JsonResponse
    {
        $visitor = $request->attributes->get('live_chat_visitor');
        $channelName = (string) $request->input('channel_name');
        $socketId = (string) $request->input('socket_id');

        if (!$channelName || !$socketId) {
            return response()->json(['error' => 'Missing parameters'], 400);
        }

        // private-live-chat.{id}
        if (preg_match('/^private-live-chat\.(\d+)$/', $channelName, $m)) {
            $conversation = LiveChatConversation::query()->find($m[1]);
            if (!$conversation || (int) $conversation->visitor_id !== (int) $visitor->id) {
                return response()->json(['error' => 'Forbidden'], 403);
            }

            $connection = config('broadcasting.default');
            $key = config("broadcasting.connections.{$connection}.key");
            $secret = config("broadcasting.connections.{$connection}.secret");
            $signature = hash_hmac('sha256', $socketId . ':' . $channelName, $secret);

            return response()->json([
                'auth' => $key . ':' . $signature,
            ]);
        }

        return response()->json(['error' => 'Forbidden'], 403);
    }

    private function resolveOptionalParticipant(Request $request): User|MetalTrader|null
    {
        $user = Auth::guard('user-api')->user();
        if ($user instanceof User) {
            return $user;
        }

        $trader = Auth::guard('metal-trader-api')->user();
        if ($trader instanceof MetalTrader) {
            return $trader;
        }

        return null;
    }

    /**
     * Accepts 0938..., 938..., +98938..., 98938... and normalizes to 09XXXXXXXXX.
     */
    private function normalizeMobilePhone(string $phone): string
    {
        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $arabic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $english = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        $phone = str_replace($persian, $english, $phone);
        $phone = str_replace($arabic, $english, $phone);
        $phone = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($phone, '98') && strlen($phone) === 12) {
            $phone = '0' . substr($phone, 2);
        }

        if (strlen($phone) === 10 && str_starts_with($phone, '9')) {
            $phone = '0' . $phone;
        }

        return $phone;
    }
}
