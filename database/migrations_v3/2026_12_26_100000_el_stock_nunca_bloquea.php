<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// El inventario es control: ninguna venta, merma ni ajuste se frena por stock; el lote vencido sí.
return new class extends Migration
{
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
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
            -- El stock es control y no candado: ninguna salida se frena por lo físico ni por lo apartado.
            libre := true;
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
            CREATE OR REPLACE FUNCTION app.apply_inventory_reservation() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,app AS $$
            DECLARE st text; line_qty numeric; lot_balance numeric; lot_reserved numeric; line_used numeric; ch text; libre boolean;
            BEGIN
            SELECT status,channel INTO st,ch FROM app.sales WHERE id=NEW.sale_id FOR UPDATE;
            -- Todos los canales apartan aunque no alcance: el stock puede quedar en negativo.
            libre := true;
            IF TG_OP='INSERT' THEN
            IF NEW.status<>'active' OR NEW.expires_at<=clock_timestamp() OR st NOT IN ('draft','pending','confirmed') THEN RAISE EXCEPTION 'Invalid active reservation' USING ERRCODE='23514'; END IF;
            SELECT quantity INTO line_qty FROM app.sale_items WHERE id=NEW.sale_item_id AND business_product_id=NEW.business_product_id;
            IF NOT FOUND THEN RAISE EXCEPTION 'Reservation item mismatch' USING ERRCODE='23514'; END IF;
            PERFORM 1 FROM app.inventory_stocks WHERE business_product_id=NEW.business_product_id FOR UPDATE;
            IF NOT FOUND THEN RAISE EXCEPTION 'Stock missing' USING ERRCODE='23503'; END IF;
            SELECT coalesce(sum(quantity),0) INTO line_used FROM app.inventory_reservations WHERE sale_item_id=NEW.sale_item_id AND status='active';
            SELECT line_used-coalesce(sum(quantity_delta),0) INTO line_used FROM app.inventory_movements WHERE sale_item_id=NEW.sale_item_id AND movement_type IN ('sale','return_in');
            IF line_used+NEW.quantity>line_qty THEN RAISE EXCEPTION 'Reservation exceeds sale item quantity' USING ERRCODE='23514'; END IF;
            IF NEW.batch_id IS NOT NULL AND EXISTS(SELECT 1 FROM app.inventory_batches b WHERE b.id=NEW.batch_id AND b.expiration_date<(clock_timestamp() AT TIME ZONE (SELECT biz.timezone FROM app.business_products bp JOIN app.businesses biz ON biz.id=bp.business_id WHERE bp.id=NEW.business_product_id))::date) THEN RAISE EXCEPTION 'Lot expired' USING ERRCODE='23514'; END IF;
            SELECT coalesce(sum(quantity_delta),0) INTO lot_balance FROM app.inventory_movements WHERE business_product_id=NEW.business_product_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id;
            SELECT coalesce(sum(quantity),0) INTO lot_reserved FROM app.inventory_reservations WHERE business_product_id=NEW.business_product_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id AND status='active';
            IF NOT libre AND lot_balance-lot_reserved<NEW.quantity THEN RAISE EXCEPTION 'Insufficient selected lot stock' USING ERRCODE='23514'; END IF;
            UPDATE app.inventory_stocks SET reserved=reserved+NEW.quantity,updated_at=clock_timestamp() WHERE business_product_id=NEW.business_product_id AND (libre OR on_hand-reserved>=NEW.quantity);
            IF NOT FOUND THEN RAISE EXCEPTION 'Insufficient available stock' USING ERRCODE='23514'; END IF;
            ELSE
            IF OLD.status<>'active' OR NEW.status NOT IN ('released','consumed','expired') OR (to_jsonb(NEW)-'status') IS DISTINCT FROM (to_jsonb(OLD)-'status') THEN RAISE EXCEPTION 'Invalid reservation transition' USING ERRCODE='23514'; END IF;
            IF NEW.status='expired' AND NEW.expires_at>clock_timestamp() THEN RAISE EXCEPTION 'Reservation has not expired' USING ERRCODE='23514'; END IF;
            IF NEW.status='consumed' AND NOT EXISTS(SELECT 1 FROM app.inventory_movements WHERE reservation_id=NEW.id AND business_product_id=NEW.business_product_id AND sale_item_id=NEW.sale_item_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id AND quantity_delta=-NEW.quantity AND movement_type='sale') THEN RAISE EXCEPTION 'Consumption requires matching stock movement' USING ERRCODE='23514'; END IF;
            UPDATE app.inventory_stocks SET reserved=reserved-OLD.quantity,updated_at=clock_timestamp() WHERE business_product_id=OLD.business_product_id;
            END IF;
            RETURN NEW;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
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
            CREATE OR REPLACE FUNCTION app.apply_inventory_reservation() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,app AS $$
            DECLARE st text; line_qty numeric; lot_balance numeric; lot_reserved numeric; line_used numeric; ch text; libre boolean;
            BEGIN
            SELECT status,channel INTO st,ch FROM app.sales WHERE id=NEW.sale_id FOR UPDATE;
            -- ADR-005, excepción: el pedido de la app y del chat aparta aunque no alcance, como hoy.
            libre := ch IN ('app','chat');
            IF TG_OP='INSERT' THEN
            IF NEW.status<>'active' OR NEW.expires_at<=clock_timestamp() OR st NOT IN ('draft','pending','confirmed') THEN RAISE EXCEPTION 'Invalid active reservation' USING ERRCODE='23514'; END IF;
            SELECT quantity INTO line_qty FROM app.sale_items WHERE id=NEW.sale_item_id AND business_product_id=NEW.business_product_id;
            IF NOT FOUND THEN RAISE EXCEPTION 'Reservation item mismatch' USING ERRCODE='23514'; END IF;
            PERFORM 1 FROM app.inventory_stocks WHERE business_product_id=NEW.business_product_id FOR UPDATE;
            IF NOT FOUND THEN RAISE EXCEPTION 'Stock missing' USING ERRCODE='23503'; END IF;
            SELECT coalesce(sum(quantity),0) INTO line_used FROM app.inventory_reservations WHERE sale_item_id=NEW.sale_item_id AND status='active';
            SELECT line_used-coalesce(sum(quantity_delta),0) INTO line_used FROM app.inventory_movements WHERE sale_item_id=NEW.sale_item_id AND movement_type IN ('sale','return_in');
            IF line_used+NEW.quantity>line_qty THEN RAISE EXCEPTION 'Reservation exceeds sale item quantity' USING ERRCODE='23514'; END IF;
            IF NEW.batch_id IS NOT NULL AND EXISTS(SELECT 1 FROM app.inventory_batches b WHERE b.id=NEW.batch_id AND b.expiration_date<(clock_timestamp() AT TIME ZONE (SELECT biz.timezone FROM app.business_products bp JOIN app.businesses biz ON biz.id=bp.business_id WHERE bp.id=NEW.business_product_id))::date) THEN RAISE EXCEPTION 'Lot expired' USING ERRCODE='23514'; END IF;
            SELECT coalesce(sum(quantity_delta),0) INTO lot_balance FROM app.inventory_movements WHERE business_product_id=NEW.business_product_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id;
            SELECT coalesce(sum(quantity),0) INTO lot_reserved FROM app.inventory_reservations WHERE business_product_id=NEW.business_product_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id AND status='active';
            IF NOT libre AND lot_balance-lot_reserved<NEW.quantity THEN RAISE EXCEPTION 'Insufficient selected lot stock' USING ERRCODE='23514'; END IF;
            UPDATE app.inventory_stocks SET reserved=reserved+NEW.quantity,updated_at=clock_timestamp() WHERE business_product_id=NEW.business_product_id AND (libre OR on_hand-reserved>=NEW.quantity);
            IF NOT FOUND THEN RAISE EXCEPTION 'Insufficient available stock' USING ERRCODE='23514'; END IF;
            ELSE
            IF OLD.status<>'active' OR NEW.status NOT IN ('released','consumed','expired') OR (to_jsonb(NEW)-'status') IS DISTINCT FROM (to_jsonb(OLD)-'status') THEN RAISE EXCEPTION 'Invalid reservation transition' USING ERRCODE='23514'; END IF;
            IF NEW.status='expired' AND NEW.expires_at>clock_timestamp() THEN RAISE EXCEPTION 'Reservation has not expired' USING ERRCODE='23514'; END IF;
            IF NEW.status='consumed' AND NOT EXISTS(SELECT 1 FROM app.inventory_movements WHERE reservation_id=NEW.id AND business_product_id=NEW.business_product_id AND sale_item_id=NEW.sale_item_id AND batch_id IS NOT DISTINCT FROM NEW.batch_id AND quantity_delta=-NEW.quantity AND movement_type='sale') THEN RAISE EXCEPTION 'Consumption requires matching stock movement' USING ERRCODE='23514'; END IF;
            UPDATE app.inventory_stocks SET reserved=reserved-OLD.quantity,updated_at=clock_timestamp() WHERE business_product_id=OLD.business_product_id;
            END IF;
            RETURN NEW;
            END;
            $$;
            SQL);
    }
};
