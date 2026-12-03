<?php

namespace App\Jobs;

use App\Services\LiveChatService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * روزانه گفتگوهای چت آنلاین را که بیش از ۷ روز از آخرین پیام‌شان گذشته حذف می‌کند.
 */
class PurgeStaleLiveChatConversationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(LiveChatService $liveChat): void
    {
        $date = now(config('app.timezone'))->toDateString();
        $lockKey = "job:live-chat-purge-stale:{$date}";

        $lock = Cache::lock($lockKey, 300);

        if (!$lock->get()) {
            return;
        }

        try {
            $count = $liveChat->purgeStaleConversations(7);

            Log::info('PurgeStaleLiveChatConversationsJob completed', [
                'date' => $date,
                'deleted' => $count,
            ]);
        } finally {
            optional($lock)->release();
        }
    }
}
