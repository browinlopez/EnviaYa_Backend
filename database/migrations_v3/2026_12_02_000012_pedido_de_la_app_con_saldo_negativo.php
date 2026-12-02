<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Excepción aprobada (ADR-005): el pedido de la app y del chat no se frena por saldo, como hoy.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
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

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.apply_inventory_reservation() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,app AS $$
            DECLARE st text; line_qty numeric; lot_balance numeric; lot_reserved numeric; line_used numeric;
            BEGIN
            SELECT status INTO st FROM app.sales WHERE id=NEW.sale_id FOR UPDATE;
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
            IF lot_balance-lot_reserved<NEW.quantity THEN RAISE EXCEPTION 'Insufficient selected lot stock' USING ERRCODE='23514'; END IF;
            UPDATE app.inventory_stocks SET reserved=reserved+NEW.quantity,updated_at=clock_timestamp() WHERE business_product_id=NEW.business_product_id AND on_hand-reserved>=NEW.quantity;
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
