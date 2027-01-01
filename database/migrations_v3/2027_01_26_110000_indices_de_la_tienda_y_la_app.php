<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Medido en producción: la campana leía 818 avisos para mostrar 50 y los chats ordenaban 1.406.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE INDEX IF NOT EXISTS ix_notifications_user_feed
                ON app.notifications (user_id, notified_at DESC, id DESC) WHERE status = 1;
            CREATE INDEX IF NOT EXISTS ix_messages_chat_id_id ON app.messages (chat_id, id);
            CREATE INDEX IF NOT EXISTS ix_messages_chat_created
                ON app.messages (chat_id, created_at DESC, id DESC);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.ix_messages_chat_created;
            DROP INDEX IF EXISTS app.ix_messages_chat_id_id;
            DROP INDEX IF EXISTS app.ix_notifications_user_feed;
            SQL);
    }
};
