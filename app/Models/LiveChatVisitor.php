<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LiveChatVisitor extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'meta' => 'array',
        'last_seen_at' => 'datetime',
    ];

    public function conversations(): HasMany
    {
        return $this->hasMany(LiveChatConversation::class, 'visitor_id');
    }

    public function displayName(): string
    {
        if ($this->name) {
            return $this->name;
        }

        if ($this->phone) {
            return $this->phone;
        }

        return 'مهمان';
    }
}
