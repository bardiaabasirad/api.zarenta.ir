<?php

use App\Models\Admin;
use App\Models\MetalTrader;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Client Channels
|--------------------------------------------------------------------------
*/

// Private channels for clients
Broadcast::channel('rates-{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
}, ['guards' => ['metal-trader-api']]);

Broadcast::channel('order-{orderId}', function ($user, $orderId) {
    return \App\Models\MetalOrder::where('tracking_code', $orderId)
        ->where('created_type', (new MetalTrader())->getMorphClass())
        ->where('created_id', $user->id)
        ->exists();
}, ['guards' => ['metal-trader-api']]);

Broadcast::channel('client-order-{clientId}', function ($user, $clientId) {
    return (int) $user->id === (int) $clientId;
}, ['guards' => ['metal-trader-api']]);

Broadcast::channel('dealing-group-{groupId}', function ($metalTrader, $groupId) {
    return \App\Models\DealingGroup::where('id', $groupId)->exists();
//    return $metalTrader->dealing_group_id === $groupId;
}, ['guards' => ['metal-trader-api']]);

Broadcast::channel('metal-trader-{metalTraderId}', function ($metalTrader, $metalTraderId) {
    return (int) $metalTrader->id === (int) $metalTraderId;
}, ['guards' => ['metal-trader-api']]);

// Presence Channels for metal traders + admins (admin UI watches trader online status)
Broadcast::channel('online-clients', function ($user) {
    if ($user instanceof MetalTrader) {
        // last_seen فقط هنگام قطع حضور (leave) ثبت می‌شود، نه هنگام join یا درخواست API
        return [
            // id باید بین گاردها یکتا باشد تا ادمین و تریدر با id یکسان تداخل نکنند
            'id' => 'metal_trader-'.$user->id,
            'entity_id' => $user->id,
            'type' => (new MetalTrader())->getMorphClass(),
            'name' => $user->name ?? 'Unknown',
            'connected_at' => now()->toIso8601String(),
        ];
    }

    if ($user instanceof Admin) {
        return [
            'id' => 'admin-'.$user->id,
            'entity_id' => $user->id,
            'type' => (new Admin())->getMorphClass(),
            'name' => $user->name ?? 'Admin',
            'connected_at' => now()->toIso8601String(),
        ];
    }

    return false;
}, ['guards' => ['metal-trader-api', 'admin-api']]);

/*
|--------------------------------------------------------------------------
| User Channels
|--------------------------------------------------------------------------
*/

// Private channels for users
Broadcast::channel('user-bullion-order-{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
}, ['guards' => ['user-api']]);

Broadcast::channel('bullion-order-{orderId}', function ($user, $orderId) {
    return \App\Models\MetalOrder::where('tracking_code', $orderId)
        ->where('created_type', (new User())->getMorphClass())
        ->where('created_id', $user->id)
        ->exists();
}, ['guards' => ['user-api']]);

Broadcast::channel('user-{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
}, ['guards' => ['user-api']]);

Broadcast::channel('user-balance-{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
}, ['guards' => ['user-api']]);

Broadcast::channel('user-rates-{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
}, ['guards' => ['user-api']]);

// Presence Channels for shop users + admins (admin UI watches user online status)
Broadcast::channel('online-users', function ($user) {
    if ($user instanceof User) {
        // last_seen فقط هنگام قطع حضور (leave) ثبت می‌شود، نه هنگام join یا درخواست API
        return [
            'id' => 'user-'.$user->id,
            'entity_id' => $user->id,
            'type' => (new User())->getMorphClass(),
            'name' => $user->full_name ?? $user->name ?? 'Unknown',
            'connected_at' => now()->toIso8601String(),
        ];
    }

    if ($user instanceof Admin) {
        return [
            'id' => 'admin-'.$user->id,
            'entity_id' => $user->id,
            'type' => (new Admin())->getMorphClass(),
            'name' => $user->name ?? 'Admin',
            'connected_at' => now()->toIso8601String(),
        ];
    }

    return false;
}, ['guards' => ['user-api', 'admin-api']]);

/*
|--------------------------------------------------------------------------
| Admin Channels
|--------------------------------------------------------------------------
*/

// Private channels for admins
Broadcast::channel('notifications-admin-{adminId}', function ($user, $adminId) {
    return (int) $user->id === (int) $adminId;
}, ['guards' => ['admin-api']]);

/*
|--------------------------------------------------------------------------
| Live Chat Channels
|--------------------------------------------------------------------------
*/

// Operator inbox feed
Broadcast::channel('live-chat.inbox', function ($user) {
    return $user instanceof Admin && $user->isAbleTo('manage-live-chat');
}, ['guards' => ['admin-api']]);

// Conversation room (admins with permission; visitors use dedicated auth endpoint)
Broadcast::channel('live-chat.{conversationId}', function ($user, $conversationId) {
    if ($user instanceof Admin && $user->isAbleTo('manage-live-chat')) {
        return true;
    }

    if ($user instanceof User) {
        return \App\Models\LiveChatConversation::query()
            ->where('id', $conversationId)
            ->where('participant_type', (new User())->getMorphClass())
            ->where('participant_id', $user->id)
            ->exists();
    }

    if ($user instanceof MetalTrader) {
        return \App\Models\LiveChatConversation::query()
            ->where('id', $conversationId)
            ->where('participant_type', (new MetalTrader())->getMorphClass())
            ->where('participant_id', $user->id)
            ->exists();
    }

    return false;
}, ['guards' => ['admin-api', 'user-api', 'metal-trader-api']]);
