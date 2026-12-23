<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Una tienda cambia cómo vende un producto (por unidad, por libra…) sin que la base lo impida.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            -- El saldo sigue a su oferta: el código lo deja en cero antes de cambiarle la unidad.
            ALTER TABLE app.inventory_stocks DROP CONSTRAINT fk_inventory_stocks_offer_unit;
            ALTER TABLE app.inventory_stocks ADD CONSTRAINT fk_inventory_stocks_offer_unit
                FOREIGN KEY (business_product_id, unit_code) REFERENCES app.business_products (id, sale_unit)
                ON UPDATE CASCADE ON DELETE RESTRICT;

            -- Lo ya vendido guarda la unidad con que se vendió; solo la línea nueva debe coincidir.
            ALTER TABLE app.sale_items DROP CONSTRAINT fk_sale_items_offer_unit;

            CREATE OR REPLACE FUNCTION app.validate_sale_item_unit() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path TO 'pg_catalog', 'app'
            AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM app.business_products bp
                               WHERE bp.id = NEW.business_product_id AND bp.sale_unit = NEW.sale_unit) THEN
                    RAISE EXCEPTION 'Sale line unit must match the offer unit' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER trg_sale_items_offer_unit
                BEFORE INSERT OR UPDATE OF business_product_id, sale_unit ON app.sale_items
                FOR EACH ROW EXECUTE FUNCTION app.validate_sale_item_unit();
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_sale_items_offer_unit ON app.sale_items;
            DROP FUNCTION IF EXISTS app.validate_sale_item_unit();
            ALTER TABLE app.sale_items ADD CONSTRAINT fk_sale_items_offer_unit
                FOREIGN KEY (business_product_id, sale_unit) REFERENCES app.business_products (id, sale_unit)
                ON DELETE RESTRICT;
            ALTER TABLE app.inventory_stocks DROP CONSTRAINT fk_inventory_stocks_offer_unit;
            ALTER TABLE app.inventory_stocks ADD CONSTRAINT fk_inventory_stocks_offer_unit
                FOREIGN KEY (business_product_id, unit_code) REFERENCES app.business_products (id, sale_unit)
                ON DELETE RESTRICT;
            SQL);
    }
};
