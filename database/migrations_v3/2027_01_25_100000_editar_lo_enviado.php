<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.push_campaigns
                ADD COLUMN IF NOT EXISTS edited_at timestamptz,
                ADD COLUMN IF NOT EXISTS edited_by bigint,
                ADD COLUMN IF NOT EXISTS withdrawn_at timestamptz,
                ADD COLUMN IF NOT EXISTS withdrawn_by bigint;

            ALTER TABLE app.complex_announcements
                ADD COLUMN IF NOT EXISTS edited_at timestamptz,
                ADD COLUMN IF NOT EXISTS edited_by bigint;

            -- Corregir o retirar una campaña busca sus avisos por el número que llevan dentro.
            CREATE INDEX IF NOT EXISTS ix_notifications_campaign ON app.notifications ((data->>'campaign_id')) WHERE type = 'anuncio';
            CREATE INDEX IF NOT EXISTS ix_notifications_announcement ON app.notifications ((data->>'announcement_id')) WHERE type = 'comunicado_conjunto';
        SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.ix_notifications_announcement;
            DROP INDEX IF EXISTS app.ix_notifications_campaign;
            ALTER TABLE app.complex_announcements DROP COLUMN IF EXISTS edited_by, DROP COLUMN IF EXISTS edited_at;
            ALTER TABLE app.push_campaigns
                DROP COLUMN IF EXISTS withdrawn_by, DROP COLUMN IF EXISTS withdrawn_at,
                DROP COLUMN IF EXISTS edited_by, DROP COLUMN IF EXISTS edited_at;
        SQL);
    }
};
