<?php

namespace App\Http\Middleware;

use App\Services\LiveChatService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateLiveChatVisitor
{
    public function __construct(private readonly LiveChatService $liveChat)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->header('X-Live-Chat-Token');

        if (!$token) {
            return response()->json(['message' => 'توکن چت یافت نشد.'], 401);
        }

        $visitor = $this->liveChat->resolveVisitorByToken($token);

        if (!$visitor) {
            return response()->json(['message' => 'جلسه چت نامعتبر است.'], 401);
        }

        $visitor->update(['last_seen_at' => now()]);
        $request->attributes->set('live_chat_visitor', $visitor);

        return $next($request);
    }
}
