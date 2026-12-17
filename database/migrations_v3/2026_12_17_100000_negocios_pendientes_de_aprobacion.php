<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // El DEFAULT aprueba a los que ya existen: la migración no puede esconder ninguna tienda visible.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.businesses
                ADD COLUMN IF NOT EXISTS approval_status varchar(20) NOT NULL DEFAULT 'aprobado',
                ADD COLUMN IF NOT EXISTS approval_reviewed_by bigint,
                ADD COLUMN IF NOT EXISTS approval_reviewed_at timestamptz,
                ADD COLUMN IF NOT EXISTS approval_rejection_reason text;

            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_businesses_approval_status') THEN
                    ALTER TABLE app.businesses ADD CONSTRAINT ck_businesses_approval_status
                        CHECK (approval_status IN ('pendiente', 'aprobado', 'rechazado'));
                END IF;
                -- La app de compradores filtra por is_active: así ninguna consulta muestra una sin aprobar.
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_businesses_active_only_if_approved') THEN
                    ALTER TABLE app.businesses ADD CONSTRAINT ck_businesses_active_only_if_approved
                        CHECK (approval_status = 'aprobado' OR is_active = false);
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_businesses_approval_reviewed_by') THEN
                    ALTER TABLE app.businesses ADD CONSTRAINT fk_businesses_approval_reviewed_by
                        FOREIGN KEY (approval_reviewed_by) REFERENCES app.users (id) ON DELETE SET NULL;
                END IF;
            END
            $$;

            CREATE INDEX IF NOT EXISTS businesses_approval_reviewed_by_idx
                ON app.businesses (approval_reviewed_by);
            -- La cola del panel solo mira las pendientes, que son pocas frente al total.
            CREATE INDEX IF NOT EXISTS businesses_pending_approval_idx
                ON app.businesses (created_at) WHERE approval_status = 'pendiente';
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.businesses_pending_approval_idx;
            DROP INDEX IF EXISTS app.businesses_approval_reviewed_by_idx;
            ALTER TABLE app.businesses
                DROP CONSTRAINT IF EXISTS fk_businesses_approval_reviewed_by,
                DROP CONSTRAINT IF EXISTS ck_businesses_active_only_if_approved,
                DROP CONSTRAINT IF EXISTS ck_businesses_approval_status,
                DROP COLUMN IF EXISTS approval_rejection_reason,
                DROP COLUMN IF EXISTS approval_reviewed_at,
                DROP COLUMN IF EXISTS approval_reviewed_by,
                DROP COLUMN IF EXISTS approval_status;
            SQL);
    }
};
