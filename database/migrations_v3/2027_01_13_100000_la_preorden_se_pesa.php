<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Lo pesado en la preorden pasa al pedido: esa línea ya no se vuelve a pesar antes de despachar.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.preorder_items
                ADD COLUMN IF NOT EXISTS weighed_at timestamptz,
                ADD COLUMN IF NOT EXISTS weighed_by bigint,
                ADD COLUMN IF NOT EXISTS weighed_qty numeric(16,3);
            -- En la unidad de venta de la tienda (libras, kilos o gramos), como la cantidad de la línea.
            ALTER TABLE app.preorder_items DROP CONSTRAINT IF EXISTS ck_preorder_items_weighed_qty;
            ALTER TABLE app.preorder_items ADD CONSTRAINT ck_preorder_items_weighed_qty
                CHECK (weighed_qty IS NULL OR (weighed_qty > 0 AND weighed_qty <> 'NaN'::numeric));
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.preorder_items DROP CONSTRAINT IF EXISTS ck_preorder_items_weighed_qty;
            ALTER TABLE app.preorder_items
                DROP COLUMN IF EXISTS weighed_qty,
                DROP COLUMN IF EXISTS weighed_by,
                DROP COLUMN IF EXISTS weighed_at;
            SQL);
    }
};
