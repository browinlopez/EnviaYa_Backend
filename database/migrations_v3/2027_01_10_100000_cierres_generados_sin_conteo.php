<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Un cierre puede quedar generado después, sin conteo: la caja no se contó y no hay descuadre que mostrar.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.cash_day_closings ADD COLUMN IF NOT EXISTS generated boolean NOT NULL DEFAULT false;
            ALTER TABLE app.cash_day_closings
                ALTER COLUMN cash_day_count_id DROP NOT NULL,
                ALTER COLUMN counted_amount DROP NOT NULL,
                ALTER COLUMN difference DROP NOT NULL;

            -- El contado o nada: un cierre con conteo trae los tres datos; uno generado, ninguno.
            ALTER TABLE app.cash_day_closings DROP CONSTRAINT IF EXISTS ck_cash_day_closings_conteo;
            ALTER TABLE app.cash_day_closings ADD CONSTRAINT ck_cash_day_closings_conteo CHECK (
                CASE WHEN generated
                    THEN cash_day_count_id IS NULL AND counted_amount IS NULL AND difference IS NULL
                    ELSE cash_day_count_id IS NOT NULL AND counted_amount IS NOT NULL AND difference IS NOT NULL
                END
            );

            -- Un solo cierre generado por tienda y día: volver a correr el relleno no duplica.
            CREATE UNIQUE INDEX IF NOT EXISTS uq_cash_day_closings_generado
                ON app.cash_day_closings (business_id, day) WHERE generated;
            SQL);
    }

    public function down(): void
    {
        // No se deshace: volver a exigir el conteo dejaría sin lugar los cierres generados.
    }
};
