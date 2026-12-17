<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Sin estado, la lista de fallos y novedades solo crecía y nadie sabía qué ya se había atendido.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.client_errors
                ADD COLUMN IF NOT EXISTS status varchar(12) NOT NULL DEFAULT 'abierto',
                ADD COLUMN IF NOT EXISTS status_note text,
                ADD COLUMN IF NOT EXISTS status_by bigint,
                ADD COLUMN IF NOT EXISTS status_at timestamptz;

            ALTER TABLE app.delivery_issues
                ADD COLUMN IF NOT EXISTS handled_at timestamptz,
                ADD COLUMN IF NOT EXISTS handled_by bigint,
                ADD COLUMN IF NOT EXISTS handled_note text;

            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_client_errors_status') THEN
                    ALTER TABLE app.client_errors ADD CONSTRAINT ck_client_errors_status
                        CHECK (status IN ('abierto', 'resuelto', 'ignorado'));
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_client_errors_status_by') THEN
                    ALTER TABLE app.client_errors ADD CONSTRAINT fk_client_errors_status_by
                        FOREIGN KEY (status_by) REFERENCES app.users (id) ON DELETE SET NULL;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_delivery_issues_handled_by') THEN
                    ALTER TABLE app.delivery_issues ADD CONSTRAINT fk_delivery_issues_handled_by
                        FOREIGN KEY (handled_by) REFERENCES app.users (id) ON DELETE SET NULL;
                END IF;
            END
            $$;

            CREATE INDEX IF NOT EXISTS client_errors_status_by_idx ON app.client_errors (status_by);
            CREATE INDEX IF NOT EXISTS delivery_issues_handled_by_idx ON app.delivery_issues (handled_by);
            -- El resumen agrupa los abiertos de la semana: la mayoría de filas viejas quedarán cerradas.
            CREATE INDEX IF NOT EXISTS client_errors_open_created_at_idx
                ON app.client_errors (created_at) WHERE status = 'abierto';
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.client_errors_open_created_at_idx;
            DROP INDEX IF EXISTS app.delivery_issues_handled_by_idx;
            DROP INDEX IF EXISTS app.client_errors_status_by_idx;
            ALTER TABLE app.delivery_issues
                DROP CONSTRAINT IF EXISTS fk_delivery_issues_handled_by,
                DROP COLUMN IF EXISTS handled_note,
                DROP COLUMN IF EXISTS handled_by,
                DROP COLUMN IF EXISTS handled_at;
            ALTER TABLE app.client_errors
                DROP CONSTRAINT IF EXISTS fk_client_errors_status_by,
                DROP CONSTRAINT IF EXISTS ck_client_errors_status,
                DROP COLUMN IF EXISTS status_at,
                DROP COLUMN IF EXISTS status_by,
                DROP COLUMN IF EXISTS status_note,
                DROP COLUMN IF EXISTS status;
            SQL);
    }
};
