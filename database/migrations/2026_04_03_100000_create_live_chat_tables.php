<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_chat_visitors', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('token_hash', 64)->unique();
            $table->string('name', 120)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('source', 32)->default('zarenta')->index();
            $table->json('meta')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('live_chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('source', 32)->index();
            $table->foreignId('visitor_id')->constrained('live_chat_visitors')->cascadeOnDelete();
            $table->string('participant_type', 32)->nullable();
            $table->unsignedBigInteger('participant_id')->nullable();
            $table->enum('status', ['open', 'pending', 'closed'])->default('open')->index();
            $table->foreignId('assigned_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->unsignedInteger('unread_admin_count')->default(0);
            $table->unsignedInteger('unread_visitor_count')->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['participant_type', 'participant_id'], 'lc_participant_idx');
            $table->index(['status', 'last_message_at'], 'lc_status_last_msg_idx');
        });

        Schema::create('live_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('live_chat_conversation_id')
                ->constrained('live_chat_conversations')
                ->cascadeOnDelete();
            $table->enum('type', ['text', 'image', 'system'])->default('text');
            $table->text('body')->nullable();
            $table->string('image_path', 500)->nullable();
            $table->string('sender_type', 32);
            $table->unsignedBigInteger('sender_id')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['live_chat_conversation_id', 'created_at'], 'lcm_conv_created_idx');
            $table->index(['sender_type', 'sender_id'], 'lcm_sender_idx');
        });

        Schema::table('admins', function (Blueprint $table) {
            $table->boolean('live_chat_available')->default(false)->after('avatar');
            $table->timestamp('live_chat_available_at')->nullable()->after('live_chat_available');
        });

        if (!DB::table('permissions')->where('name', 'manage-live-chat')->exists()) {
            $permissionId = DB::table('permissions')->insertGetId([
                'name' => 'manage-live-chat',
                'display_name' => 'مدیریت چت آنلاین',
                'description' => 'manage live chat',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $roleIds = DB::table('roles')->pluck('id');
            foreach ($roleIds as $roleId) {
                DB::table('permission_role')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]);
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'manage-live-chat')->value('id');
        if ($permissionId) {
            DB::table('permission_role')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        Schema::table('admins', function (Blueprint $table) {
            $table->dropColumn(['live_chat_available', 'live_chat_available_at']);
        });

        Schema::dropIfExists('live_chat_messages');
        Schema::dropIfExists('live_chat_conversations');
        Schema::dropIfExists('live_chat_visitors');
    }
};
