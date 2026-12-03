<?php

namespace App\Models;

use App\Constants\LiveChatStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class LiveChatConversation extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'last_message_at' => 'datetime',
        'closed_at' => 'datetime',
        'unread_admin_count' => 'integer',
        'unread_visitor_count' => 'integer',
    ];

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(LiveChatVisitor::class, 'visitor_id');
    }

    public function participant(): MorphTo
    {
        return $this->morphTo();
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_admin_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(LiveChatMessage::class, 'live_chat_conversation_id')->orderBy('id');
    }

    public function isClosed(): bool
    {
        return $this->status === LiveChatStatus::CLOSED;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, LiveChatStatus::openStatuses(), true);
    }
}
