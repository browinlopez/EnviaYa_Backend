<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // La libra se guarda en gramos (ADR-004); sin esta marca la API no sabría volver a decir «libra».
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.business_products ADD COLUMN display_unit text;
            ALTER TABLE app.business_products ADD CONSTRAINT ck_business_products_display_unit
                CHECK (display_unit IS NULL OR (display_unit = 'lb' AND sale_unit = 'g'));
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.business_products DROP CONSTRAINT IF EXISTS ck_business_products_display_unit;
            ALTER TABLE app.business_products DROP COLUMN IF EXISTS display_unit;
            SQL);
    }
};
