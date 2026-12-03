<?php

namespace App\Constants;

class LiveChatStatus
{
    public const OPEN = 'open';
    public const PENDING = 'pending';
    public const CLOSED = 'closed';

    public static function openStatuses(): array
    {
        return [self::OPEN, self::PENDING];
    }

    public static function closedStatuses(): array
    {
        return [self::CLOSED];
    }
}
