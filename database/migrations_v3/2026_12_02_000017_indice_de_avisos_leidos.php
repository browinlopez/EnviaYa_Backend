<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // ADR-008 §3: la poda diaria busca los leídos por fecha; sin índice recorrería toda la tabla.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE INDEX idx_notifications_notified_at_read ON app.notifications (notified_at) WHERE is_read;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.idx_notifications_notified_at_read;
            SQL);
    }
};
