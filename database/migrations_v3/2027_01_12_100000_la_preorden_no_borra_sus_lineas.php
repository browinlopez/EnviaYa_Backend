<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Borrado suave en la preorden: lo que se quita queda marcado con fecha y quién, y no suma.
return new class extends Migration
{
    // Le quita el borrado que le dio 000018: la prueba de permisos lo descuenta.
    public const SIN_BORRADO = ['preorder_items'];

    public function up(): void
    {
        $rol = $this->rol();

        DB::connection($this->getConnection())->unprepared(<<<SQL
            ALTER TABLE app.preorder_items
                ADD COLUMN IF NOT EXISTS position integer,
                ADD COLUMN IF NOT EXISTS removed_at timestamptz,
                ADD COLUMN IF NOT EXISTS removed_by bigint;
            -- El orden de la tarjeta: las que ya existen lo toman de su id.
            UPDATE app.preorder_items i SET position = o.n
                FROM (SELECT id, row_number() OVER (PARTITION BY preorder_id ORDER BY id) - 1 AS n
                      FROM app.preorder_items) o
                WHERE o.id = i.id AND i.position IS NULL;
            CREATE INDEX IF NOT EXISTS ix_preorder_items_vigentes
                ON app.preorder_items (preorder_id, position) WHERE removed_at IS NULL;
            CREATE OR REPLACE VIEW app.v_preorder_totals WITH (security_invoker=true) AS
            SELECT p.id AS preorder_id,p.business_id,p.status,p.sale_id,coalesce(sum(coalesce(i.agreed_amount,round(i.quantity*i.unit_price,2))),0) AS quoted_total FROM app.preorders p LEFT JOIN app.preorder_items i ON i.preorder_id=p.id AND i.removed_at IS NULL GROUP BY p.id;
            REVOKE DELETE ON app.preorder_items FROM {$rol};
            SQL);
    }

    public function down(): void
    {
        $rol = $this->rol();

        DB::connection($this->getConnection())->unprepared(<<<SQL
            GRANT DELETE ON app.preorder_items TO {$rol};
            CREATE OR REPLACE VIEW app.v_preorder_totals WITH (security_invoker=true) AS
            SELECT p.id AS preorder_id,p.business_id,p.status,p.sale_id,coalesce(sum(coalesce(i.agreed_amount,round(i.quantity*i.unit_price,2))),0) AS quoted_total FROM app.preorders p LEFT JOIN app.preorder_items i ON i.preorder_id=p.id GROUP BY p.id;
            DROP INDEX IF EXISTS app.ix_preorder_items_vigentes;
            ALTER TABLE app.preorder_items
                DROP COLUMN IF EXISTS removed_by,
                DROP COLUMN IF EXISTS removed_at,
                DROP COLUMN IF EXISTS position;
            SQL);
    }

    private function rol(): string
    {
        $nombre = (string) config('database.connections.pgsql_v3.username');

        return '"'.str_replace('"', '""', $nombre).'"';
    }
};
