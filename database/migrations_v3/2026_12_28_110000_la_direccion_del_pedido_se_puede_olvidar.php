<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Ley 1581: confirmado el pedido, la dirección no se cambia; solo se borra con la cuenta de baja.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.guard_sale_address() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, app AS $f$
            BEGIN
              IF NEW.id = OLD.id AND NEW.sale_id = OLD.sale_id AND NEW.created_at = OLD.created_at
                AND NEW.municipality_name IS NOT DISTINCT FROM OLD.municipality_name
                AND NEW.address_line = 'Dirección eliminada'
                AND num_nonnulls(NEW.complex_name, NEW.tower, NEW.apartment, NEW.latitude, NEW.longitude,
                  NEW.recipient_name, NEW.recipient_phone, NEW.user_address_id) = 0
                AND EXISTS (SELECT 1 FROM app.sales s JOIN app.buyers b ON b.id = s.buyer_id
                  JOIN app.users u ON u.id = b.user_id WHERE s.id = OLD.sale_id AND u.deleted_at IS NOT NULL)
              THEN RETURN NEW; END IF;
              PERFORM 1 FROM app.sales WHERE id = OLD.sale_id AND status IN ('draft', 'pending') FOR UPDATE;
              IF NOT FOUND OR NEW.sale_id <> OLD.sale_id THEN
                RAISE EXCEPTION 'Confirmed sale data is immutable' USING ERRCODE = '23514';
              END IF;
              RETURN NEW;
            END;
            $f$;
            DROP TRIGGER IF EXISTS trg_sale_addresses_editable ON app.sale_addresses;
            CREATE TRIGGER trg_sale_addresses_editable BEFORE INSERT OR DELETE ON app.sale_addresses
              FOR EACH ROW EXECUTE FUNCTION app.guard_sale_child();
            DROP TRIGGER IF EXISTS trg_sale_addresses_update ON app.sale_addresses;
            CREATE TRIGGER trg_sale_addresses_update BEFORE UPDATE ON app.sale_addresses
              FOR EACH ROW EXECUTE FUNCTION app.guard_sale_address();
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_sale_addresses_update ON app.sale_addresses;
            DROP TRIGGER IF EXISTS trg_sale_addresses_editable ON app.sale_addresses;
            CREATE TRIGGER trg_sale_addresses_editable BEFORE INSERT OR DELETE OR UPDATE ON app.sale_addresses
              FOR EACH ROW EXECUTE FUNCTION app.guard_sale_child();
            DROP FUNCTION IF EXISTS app.guard_sale_address();
            SQL);
    }
};
