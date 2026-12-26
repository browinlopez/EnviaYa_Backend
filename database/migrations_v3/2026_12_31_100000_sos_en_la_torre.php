<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// La Torre lista los SOS y los marca «Atendido» con quién y cuándo, sin cerrar el incidente.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.safety_incidents ADD COLUMN IF NOT EXISTS is_sos boolean NOT NULL DEFAULT false;
            ALTER TABLE app.safety_incidents ADD COLUMN IF NOT EXISTS attended_at timestamptz NULL;
            ALTER TABLE app.safety_incidents ADD COLUMN IF NOT EXISTS attended_by bigint NULL;
            DO $$ BEGIN
                ALTER TABLE app.safety_incidents ADD CONSTRAINT fk_safety_incidents_attended_by
                    FOREIGN KEY (attended_by) REFERENCES app.users (id);
            EXCEPTION WHEN duplicate_object THEN NULL; END $$;
            UPDATE app.safety_incidents SET is_sos = true
             WHERE is_sos = false AND description LIKE 'SOS desde la app.%';
            CREATE INDEX IF NOT EXISTS ix_safety_incidents_sos ON app.safety_incidents (created_at DESC) WHERE is_sos;
            CREATE INDEX IF NOT EXISTS ix_safety_incidents_attended_by ON app.safety_incidents (attended_by);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS app.ix_safety_incidents_attended_by;
            DROP INDEX IF EXISTS app.ix_safety_incidents_sos;
            ALTER TABLE app.safety_incidents DROP CONSTRAINT IF EXISTS fk_safety_incidents_attended_by;
            ALTER TABLE app.safety_incidents DROP COLUMN IF EXISTS attended_by;
            ALTER TABLE app.safety_incidents DROP COLUMN IF EXISTS attended_at;
            ALTER TABLE app.safety_incidents DROP COLUMN IF EXISTS is_sos;
            SQL);
    }
};
