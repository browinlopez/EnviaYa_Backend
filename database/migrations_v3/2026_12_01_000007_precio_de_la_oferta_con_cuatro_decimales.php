<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // La libra va por gramo (ADR-004): con 2 decimales su precio no vuelve exacto; con 4, sí.
        DB::connection($this->getConnection())->unprepared($this->cambiar('numeric(16,4)'));
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared($this->cambiar('numeric(16,2)'));
    }

    // La vista y el trigger del historial dependen de `price`: se sueltan y se vuelven a crear iguales.
    private function cambiar(string $tipo): string
    {
        return <<<SQL
            DROP VIEW app.v_inventory_availability;
            DROP TRIGGER trg_business_products_price_history ON app.business_products;
            ALTER TABLE app.business_products ALTER COLUMN price TYPE {$tipo};
            ALTER TABLE app.product_price_history
                ALTER COLUMN old_price TYPE {$tipo},
                ALTER COLUMN new_price TYPE {$tipo};
            CREATE TRIGGER trg_business_products_price_history AFTER UPDATE OF price ON app.business_products
                FOR EACH ROW EXECUTE FUNCTION app.record_product_price();
            CREATE VIEW app.v_inventory_availability WITH (security_invoker=true) AS
            SELECT bp.business_id,bp.product_id,bp.id AS business_product_id,p.name AS product_name,bp.price,bp.currency,
                s.unit_code,s.on_hand,s.reserved,s.on_hand-s.reserved AS physical_available,
                s.on_hand-s.reserved-coalesce(exp.unavailable,0) AS sellable_available
            FROM app.business_products bp JOIN app.products p ON p.id=bp.product_id
                JOIN app.inventory_stocks s ON s.business_product_id=bp.id JOIN app.businesses biz ON biz.id=bp.business_id
            LEFT JOIN LATERAL (SELECT sum(coalesce((SELECT sum(m.quantity_delta) FROM app.inventory_movements m
                WHERE m.batch_id=b.id),0)-coalesce((SELECT sum(r.quantity) FROM app.inventory_reservations r
                WHERE r.batch_id=b.id AND r.status='active'),0)) AS unavailable FROM app.inventory_batches b
                WHERE b.business_product_id=bp.id
                AND b.expiration_date<(clock_timestamp() AT TIME ZONE biz.timezone)::date) exp ON true;
            SQL;
    }
};
