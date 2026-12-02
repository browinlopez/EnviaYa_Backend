<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // La línea copia el precio por gramo de la libra (ADR-005 §6): con 2 decimales no vuelve exacto.
        DB::connection($this->getConnection())->unprepared($this->cambiar('numeric(16,4)'));
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared($this->cambiar('numeric(16,2)'));
    }

    // `line_total` es generada desde `unit_price`: PostgreSQL no deja cambiar el tipo sin soltarla.
    private function cambiar(string $tipo): string
    {
        return <<<SQL
            ALTER TABLE app.sale_items DROP COLUMN line_total;
            ALTER TABLE app.sale_items ALTER COLUMN unit_price TYPE {$tipo};
            ALTER TABLE app.sale_items ADD COLUMN line_total numeric(16,2)
                GENERATED ALWAYS AS (round(quantity * unit_price, 2)) STORED;
            ALTER TABLE app.sale_items ADD CONSTRAINT ck_sale_items_line_total_finite
                CHECK (line_total <> 'NaN'::numeric);
            SQL;
    }
};
