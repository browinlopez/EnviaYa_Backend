<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Las residencias que ya existen quedan confirmadas; las nuevas nacen por confirmar.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.complex_unit_memberships
                ADD COLUMN confirmation_status text NOT NULL DEFAULT 'confirmed',
                ADD COLUMN reviewed_by bigint,
                ADD COLUMN reviewed_at timestamptz;
            ALTER TABLE app.complex_unit_memberships
                ALTER COLUMN confirmation_status SET DEFAULT 'pending',
                ADD CONSTRAINT ck_complex_unit_memberships_confirmation_status
                    CHECK (confirmation_status IN ('pending','confirmed','rejected')),
                ADD CONSTRAINT fk_complex_unit_memberships_reviewed_by
                    FOREIGN KEY (reviewed_by) REFERENCES app.users(id) ON DELETE RESTRICT;
            CREATE INDEX idx_complex_unit_memberships_pending ON app.complex_unit_memberships (complex_unit_id)
                WHERE ended_at IS NULL AND confirmation_status = 'pending';
            CREATE OR REPLACE VIEW app.v_complex_active_residents WITH (security_invoker=true) AS
            SELECT u.complex_id,u.id AS complex_unit_id,t.code AS tower_code,u.unit_code,m.user_id,m.role,m.started_at,
                m.confirmation_status
            FROM app.complex_units u JOIN app.complex_towers t ON t.id=u.tower_id
                JOIN app.complex_unit_memberships m ON m.complex_unit_id=u.id WHERE m.ended_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP VIEW IF EXISTS app.v_complex_active_residents;
            CREATE VIEW app.v_complex_active_residents WITH (security_invoker=true) AS
            SELECT u.complex_id,u.id AS complex_unit_id,t.code AS tower_code,u.unit_code,m.user_id,m.role,m.started_at
            FROM app.complex_units u JOIN app.complex_towers t ON t.id=u.tower_id
                JOIN app.complex_unit_memberships m ON m.complex_unit_id=u.id WHERE m.ended_at IS NULL;
            DROP INDEX IF EXISTS app.idx_complex_unit_memberships_pending;
            ALTER TABLE app.complex_unit_memberships
                DROP CONSTRAINT IF EXISTS fk_complex_unit_memberships_reviewed_by,
                DROP CONSTRAINT IF EXISTS ck_complex_unit_memberships_confirmation_status,
                DROP COLUMN IF EXISTS reviewed_at,
                DROP COLUMN IF EXISTS reviewed_by,
                DROP COLUMN IF EXISTS confirmation_status;
            SQL);
    }
};
