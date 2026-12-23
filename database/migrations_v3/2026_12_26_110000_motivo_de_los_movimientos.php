<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Un ajuste a mano dice por qué (merma, robo, traslado…) para que el kardex lo explique.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.inventory_movements ADD COLUMN IF NOT EXISTS reason varchar(24);
            ALTER TABLE app.inventory_movements DROP CONSTRAINT IF EXISTS ck_inventory_movements_reason;
            ALTER TABLE app.inventory_movements ADD CONSTRAINT ck_inventory_movements_reason CHECK (reason IS NULL OR reason IN (
                'merma', 'dano', 'vencido', 'consumo_propio', 'regalo', 'robo', 'correccion',
                'traslado', 'devolucion_proveedor'
            ));
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.inventory_movements DROP CONSTRAINT IF EXISTS ck_inventory_movements_reason;
            ALTER TABLE app.inventory_movements DROP COLUMN IF EXISTS reason;
            SQL);
    }
};
