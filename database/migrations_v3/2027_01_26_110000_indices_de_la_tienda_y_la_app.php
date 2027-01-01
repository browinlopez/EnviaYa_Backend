<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Índices para las listas de la tienda y de la app que crecen sin techo.
 *
 * Medido en producción (31-12-2026): la campana leía los 818 avisos de una
 * persona para quedarse con 50, y la lista de chats ordenaba los 1.406 mensajes
 * de sus conversaciones para sacar el último de cada una. Son tablas pequeñas:
 * los índices se crean en milisegundos y no bloquean el despliegue.
 */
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
