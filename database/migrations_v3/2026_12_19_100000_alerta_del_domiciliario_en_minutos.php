<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Un domiciliario se demora en minutos y una visita en horas: una sola cifra no sirve a los dos.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.residential_complexes
                ADD COLUMN IF NOT EXISTS courier_alert_minutes smallint;
            ALTER TABLE app.residential_complexes
                DROP CONSTRAINT IF EXISTS ck_residential_complexes_courier_alert_minutes_range;
            ALTER TABLE app.residential_complexes
                ADD CONSTRAINT ck_residential_complexes_courier_alert_minutes_range
                CHECK (courier_alert_minutes IS NULL OR courier_alert_minutes BETWEEN 1 AND 1440);
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.residential_complexes
                DROP CONSTRAINT IF EXISTS ck_residential_complexes_courier_alert_minutes_range;
            ALTER TABLE app.residential_complexes DROP COLUMN IF EXISTS courier_alert_minutes;
            SQL);
    }
};
