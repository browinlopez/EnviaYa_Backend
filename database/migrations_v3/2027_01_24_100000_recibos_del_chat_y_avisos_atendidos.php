<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.messages
                ADD COLUMN IF NOT EXISTS client_key uuid,
                ADD COLUMN IF NOT EXISTS reply_to_message_id bigint REFERENCES app.messages(id) ON DELETE SET NULL;
            -- De dos envíos con la misma clave solo entra uno.
            CREATE UNIQUE INDEX IF NOT EXISTS uq_messages_user_client_key ON app.messages (user_id, client_key) WHERE client_key IS NOT NULL;
            CREATE INDEX IF NOT EXISTS ix_messages_reply_to ON app.messages (reply_to_message_id) WHERE reply_to_message_id IS NOT NULL;

            ALTER TABLE app.chat_participants ADD COLUMN IF NOT EXISTS last_delivered_message_id bigint;
            -- Lo que ya leyó también le había llegado.
            UPDATE app.chat_participants SET last_delivered_message_id = last_read_message_id WHERE last_delivered_message_id IS NULL;

            ALTER TABLE app.notifications
                ADD COLUMN IF NOT EXISTS attended_at timestamptz,
                ADD COLUMN IF NOT EXISTS attended_as varchar(20);
            CREATE INDEX IF NOT EXISTS ix_notifications_open_order ON app.notifications ((data->>'order_id')) WHERE attended_at IS NULL;
            CREATE INDEX IF NOT EXISTS ix_notifications_open_type ON app.notifications (type) WHERE attended_at IS NULL;
        SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.ix_notifications_open_type;
            DROP INDEX IF EXISTS app.ix_notifications_open_order;
            ALTER TABLE app.notifications DROP COLUMN IF EXISTS attended_as, DROP COLUMN IF EXISTS attended_at;
            ALTER TABLE app.chat_participants DROP COLUMN IF EXISTS last_delivered_message_id;
            ALTER TABLE app.messages DROP COLUMN IF EXISTS reply_to_message_id, DROP COLUMN IF EXISTS client_key;
        SQL);
    }
};
