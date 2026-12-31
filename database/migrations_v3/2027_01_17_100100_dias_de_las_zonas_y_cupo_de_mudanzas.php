<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Los días de cada zona y los cupos de mudanza los pone el conjunto, no nosotros.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.complex_areas ADD COLUMN IF NOT EXISTS weekdays jsonb NOT NULL DEFAULT '[1,2,3,4,5,6,7]';
            ALTER TABLE app.complex_areas ADD CONSTRAINT ck_complex_areas_weekdays CHECK (jsonb_typeof(weekdays) = 'array');

            ALTER TABLE app.complex_move_settings ADD COLUMN IF NOT EXISTS max_at_once integer NOT NULL DEFAULT 1;
            ALTER TABLE app.complex_move_settings ADD COLUMN IF NOT EXISTS max_per_unit integer NOT NULL DEFAULT 2;
            ALTER TABLE app.complex_move_settings ADD CONSTRAINT ck_complex_move_settings_cupos
                CHECK (max_at_once BETWEEN 1 AND 10 AND max_per_unit BETWEEN 1 AND 10);

            -- El cupo ya no siempre es uno: lo cuida el candado sobre `complex_move_settings`.
            DROP INDEX IF EXISTS app.ux_complex_moves_turno;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS ux_complex_moves_turno ON app.complex_moves (complex_id, starts_at)
                WHERE status = 'confirmada';
            ALTER TABLE app.complex_move_settings DROP CONSTRAINT IF EXISTS ck_complex_move_settings_cupos;
            ALTER TABLE app.complex_move_settings DROP COLUMN IF EXISTS max_per_unit;
            ALTER TABLE app.complex_move_settings DROP COLUMN IF EXISTS max_at_once;
            ALTER TABLE app.complex_areas DROP CONSTRAINT IF EXISTS ck_complex_areas_weekdays;
            ALTER TABLE app.complex_areas DROP COLUMN IF EXISTS weekdays;
            SQL);
    }
};
