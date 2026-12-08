<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Excepción aprobada (ADR-005): el mostrador vende aunque el saldo registrado no alcance.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            ALTER TABLE app.inventory_stocks DROP CONSTRAINT ck_inventory_stocks_balance;
            ALTER TABLE app.inventory_stocks ADD CONSTRAINT ck_inventory_stocks_balance CHECK (reserved >= 0);
            CREATE OR REPLACE FUNCTION app.apply_inventory_movement() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,app AS $$
            DECLARE r app.inventory_reservations%ROWTYPE; lot_balance numeric; lot_reserved numeric; sid bigint; st text; line_qty numeric; net_delta numeric; ch text; libre boolean := false;
            BEGIN
            IF NEW.sale_item_id IS NOT NULL THEN
            SELECT sale_id,quantity INTO sid,line_qty FROM app.sale_items WHERE id=NEW.sale_item_id AND business_product_id=NEW.business_product_id;
            IF NOT FOUND THEN RAISE EXCEPTION 'Movement sale line mismatch' USING ERRCODE='23514'; END IF;
            SELECT status,channel INTO st,ch FROM app.sales WHERE id=sid FOR UPDATE;
            IF NEW.movement_type='sale' AND st<>'confirmed' THEN RAISE EXCEPTION 'Confirm sale before stock deduction' USING ERRCODE='23514'; END IF;
            IF NEW.movement_type='return_in' AND st='completed' AND NOT EXISTS(SELECT 1 FROM app.return_items ri JOIN app.returns rt ON rt.id=ri.return_id WHERE ri.id=NEW.return_item_id AND ri.sale_item_id=NEW.sale_item_id AND rt.status='approved' AND ri.restock_quantity >= (SELECT coalesce(sum(m.quantity_delta),0) FROM app.inventory_movements m WHERE m.return_item_id=ri.id)) THEN RAISE EXCEPTION 'Approved return item required' USING ERRCODE='23514'; END IF;
            IF NEW.movement_type NOT IN ('sale','return_in') OR (NEW.movement_type='return_in' AND st NOT IN ('confirmed','completed')) THEN RAISE EXCEPTION 'Invalid stock movement for sale line' USING ERRCODE='23514'; END IF;
            SELECT coalesce(sum(quantity_delta),0) INTO net_delta FROM app.inventory_movements WHERE sale_item_id=NEW.sale_item_id AND movement_type IN ('sale','return_in');
            IF net_delta>0 OR -net_delta>line_qty THEN RAISE EXCEPTION 'Stock movements exceed sale line' USING ERRCODE='23514'; END IF;
            END IF;
            IF NEW.reservation_id IS NOT NULL THEN
            SELECT * INTO r FROM app.inventory_reservations WHERE id=NEW.reservation_id FOR UPDATE;
            IF NOT FOUND OR r.status<>'active' OR r.expires_at<=clock_timestamp() OR r.business_product_id<>NEW.business_product_id OR NEW.sale_item_id IS DISTINCT FROM r.sale_item_id OR NEW.batch_id IS DISTINCT FROM r.batch_id OR NEW.movement_type<>'sale' OR NEW.quantity_delta<>-r.quantity THEN RAISE EXCEPTION 'Movement does not match reservation' USING ERRCODE='23514'; END IF;
            END IF;
            -- ADR-005, excepción: el mostrador vende con saldo negativo; lo apartado y las entradas pasan.
            libre := (NEW.movement_type='sale' AND NEW.reservation_id IS NULL AND ch='pos') OR NEW.reservation_id IS NOT NULL OR NEW.quantity_delta>=0;
            PERFORM 1 FROM app.inventory_stocks WHERE business_product_id=NEW.business_product_id FOR UPDATE;
            IF NOT FOUND THEN RAISE EXCEPTION 'Inventory stock missing' USING ERRCODE='23503'; END IF;
            IF NEW.movement_type='sale' AND NEW.batch_id IS NOT NULL AND EXISTS(SELECT 1 FROM app.inventory_batches b WHERE b.id=NEW.batch_id AND b.expiration_date<(clock_timestamp() AT TIME ZONE (SELECT biz.timezone FROM app.business_products bp JOIN app.businesses biz ON biz.id=bp.business_id WHERE bp.id=NEW.business_product_id))::date) THEN RAISE EXCEPTION 'Cannot sell expired lot' USING ERRCODE='23514'; END IF;
            IF NEW.reservation_id IS NOT NULL THEN UPDATE app.inventory_reservations SET status='consumed' WHERE id=NEW.reservation_id; END IF;
            UPDATE app.inventory_stocks SET on_hand=on_hand+NEW.quantity_delta,updated_at=clock_timestamp() WHERE business_product_id=NEW.business_product_id AND (libre OR on_hand+NEW.quantity_delta>=reserved);
            IF NOT FOUND THEN RAISE EXCEPTION 'Insufficient stock for movement' USING ERRCODE='23514'; END IF;
            SELECT coalesce(sum(quantity_delta),0) INTO lot_balance FROM app.inventory_movements WHERE business_product_id=NEW.business_product_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id;
            SELECT coalesce(sum(quantity),0) INTO lot_reserved FROM app.inventory_reservations WHERE business_product_id=NEW.business_product_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id AND status='active';
            IF NOT libre AND lot_balance<lot_reserved THEN RAISE EXCEPTION 'Insufficient selected lot stock' USING ERRCODE='23514'; END IF;
            RETURN NEW;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.apply_inventory_movement() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,app AS $$
            DECLARE r app.inventory_reservations%ROWTYPE; lot_balance numeric; lot_reserved numeric; sid bigint; st text; line_qty numeric; net_delta numeric;
            BEGIN
            IF NEW.sale_item_id IS NOT NULL THEN
            SELECT sale_id,quantity INTO sid,line_qty FROM app.sale_items WHERE id=NEW.sale_item_id AND business_product_id=NEW.business_product_id;
            IF NOT FOUND THEN RAISE EXCEPTION 'Movement sale line mismatch' USING ERRCODE='23514'; END IF;
            SELECT status INTO st FROM app.sales WHERE id=sid FOR UPDATE;
            IF NEW.movement_type='sale' AND st<>'confirmed' THEN RAISE EXCEPTION 'Confirm sale before stock deduction' USING ERRCODE='23514'; END IF;
            IF NEW.movement_type='return_in' AND st='completed' AND NOT EXISTS(SELECT 1 FROM app.return_items ri JOIN app.returns rt ON rt.id=ri.return_id WHERE ri.id=NEW.return_item_id AND ri.sale_item_id=NEW.sale_item_id AND rt.status='approved' AND ri.restock_quantity >= (SELECT coalesce(sum(m.quantity_delta),0) FROM app.inventory_movements m WHERE m.return_item_id=ri.id)) THEN RAISE EXCEPTION 'Approved return item required' USING ERRCODE='23514'; END IF;
            IF NEW.movement_type NOT IN ('sale','return_in') OR (NEW.movement_type='return_in' AND st NOT IN ('confirmed','completed')) THEN RAISE EXCEPTION 'Invalid stock movement for sale line' USING ERRCODE='23514'; END IF;
            SELECT coalesce(sum(quantity_delta),0) INTO net_delta FROM app.inventory_movements WHERE sale_item_id=NEW.sale_item_id AND movement_type IN ('sale','return_in');
            IF net_delta>0 OR -net_delta>line_qty THEN RAISE EXCEPTION 'Stock movements exceed sale line' USING ERRCODE='23514'; END IF;
            END IF;
            IF NEW.reservation_id IS NOT NULL THEN
            SELECT * INTO r FROM app.inventory_reservations WHERE id=NEW.reservation_id FOR UPDATE;
            IF NOT FOUND OR r.status<>'active' OR r.expires_at<=clock_timestamp() OR r.business_product_id<>NEW.business_product_id OR NEW.sale_item_id IS DISTINCT FROM r.sale_item_id OR NEW.batch_id IS DISTINCT FROM r.batch_id OR NEW.movement_type<>'sale' OR NEW.quantity_delta<>-r.quantity THEN RAISE EXCEPTION 'Movement does not match reservation' USING ERRCODE='23514'; END IF;
            END IF;
            PERFORM 1 FROM app.inventory_stocks WHERE business_product_id=NEW.business_product_id FOR UPDATE;
            IF NOT FOUND THEN RAISE EXCEPTION 'Inventory stock missing' USING ERRCODE='23503'; END IF;
            IF NEW.movement_type='sale' AND NEW.batch_id IS NOT NULL AND EXISTS(SELECT 1 FROM app.inventory_batches b WHERE b.id=NEW.batch_id AND b.expiration_date<(clock_timestamp() AT TIME ZONE (SELECT biz.timezone FROM app.business_products bp JOIN app.businesses biz ON biz.id=bp.business_id WHERE bp.id=NEW.business_product_id))::date) THEN RAISE EXCEPTION 'Cannot sell expired lot' USING ERRCODE='23514'; END IF;
            IF NEW.reservation_id IS NOT NULL THEN UPDATE app.inventory_reservations SET status='consumed' WHERE id=NEW.reservation_id; END IF;
            UPDATE app.inventory_stocks SET on_hand=on_hand+NEW.quantity_delta,updated_at=clock_timestamp() WHERE business_product_id=NEW.business_product_id AND on_hand+NEW.quantity_delta>=reserved;
            IF NOT FOUND THEN RAISE EXCEPTION 'Insufficient stock for movement' USING ERRCODE='23514'; END IF;
            SELECT coalesce(sum(quantity_delta),0) INTO lot_balance FROM app.inventory_movements WHERE business_product_id=NEW.business_product_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id;
            SELECT coalesce(sum(quantity),0) INTO lot_reserved FROM app.inventory_reservations WHERE business_product_id=NEW.business_product_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id AND status='active';
            IF lot_balance<lot_reserved THEN RAISE EXCEPTION 'Insufficient selected lot stock' USING ERRCODE='23514'; END IF;
            RETURN NEW;
            END;
            $$;
            ALTER TABLE app.inventory_stocks DROP CONSTRAINT ck_inventory_stocks_balance;
            ALTER TABLE app.inventory_stocks ADD CONSTRAINT ck_inventory_stocks_balance
                CHECK (on_hand >= 0 AND reserved >= 0 AND reserved <= on_hand);
            SQL);
    }
};
