<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Hallazgo de la prueba de punta a punta (2026-12-05): al peso se pactan peso y plata, no toques.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.preorder_items
                ADD COLUMN requested_by_unit text,
                ADD COLUMN agreed_amount numeric(16,2),
                ADD CONSTRAINT ck_preorder_items_requested_by_unit CHECK (requested_by_unit IN ('cantidad','valor')),
                ADD CONSTRAINT ck_preorder_items_agreed_amount CHECK (agreed_amount >= 0 AND agreed_amount <> 'NaN'::numeric),
                ADD CONSTRAINT ck_preorder_items_weighed_agreement CHECK ((requested_by_unit IS NULL) = (agreed_amount IS NULL));
            CREATE OR REPLACE VIEW app.v_preorder_totals WITH (security_invoker=true) AS
            SELECT p.id AS preorder_id,p.business_id,p.status,p.sale_id,coalesce(sum(coalesce(i.agreed_amount,round(i.quantity*i.unit_price,2))),0) AS quoted_total FROM app.preorders p LEFT JOIN app.preorder_items i ON i.preorder_id=p.id GROUP BY p.id;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE VIEW app.v_preorder_totals WITH (security_invoker=true) AS
            SELECT p.id AS preorder_id,p.business_id,p.status,p.sale_id,coalesce(sum(round(i.quantity*i.unit_price,2)),0) AS quoted_total FROM app.preorders p LEFT JOIN app.preorder_items i ON i.preorder_id=p.id GROUP BY p.id;
            ALTER TABLE app.preorder_items
                DROP CONSTRAINT IF EXISTS ck_preorder_items_weighed_agreement,
                DROP CONSTRAINT IF EXISTS ck_preorder_items_agreed_amount,
                DROP CONSTRAINT IF EXISTS ck_preorder_items_requested_by_unit,
                DROP COLUMN IF EXISTS agreed_amount,
                DROP COLUMN IF EXISTS requested_by_unit;
            SQL);
    }
};
