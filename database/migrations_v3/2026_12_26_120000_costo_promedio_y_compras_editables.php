<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El costo promedio ponderado de cada oferta, y una compra sin recibir se puede editar.
return new class extends Migration
{
    // Editar una compra sin recibir reescribe sus renglones; el trigger frena los ya recibidos.
    public const CON_BORRADO = ['purchase_order_items'];

    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.business_products ADD COLUMN IF NOT EXISTS avg_cost numeric(16,4);
            ALTER TABLE app.business_products DROP CONSTRAINT IF EXISTS ck_business_products_avg_cost;
            ALTER TABLE app.business_products ADD CONSTRAINT ck_business_products_avg_cost
                CHECK (avg_cost IS NULL OR (avg_cost >= 0 AND avg_cost <> 'NaN'::numeric));
            SQL);
        DB::connection($this->getConnection())->unprepared('GRANT DELETE ON app.purchase_order_items TO '.$this->rol().';');
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');

        return '"'.str_replace('"', '""', $nombre).'"';
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared('REVOKE DELETE ON app.purchase_order_items FROM '.$this->rol().';');
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.business_products DROP CONSTRAINT IF EXISTS ck_business_products_avg_cost;
            ALTER TABLE app.business_products DROP COLUMN IF EXISTS avg_cost;
            SQL);
    }
};
