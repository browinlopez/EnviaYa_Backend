<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // ADR-006 §3: cancelar no espera a la pasarela; la devolución en curso se confirma después.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.guard_sale() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE item_subtotal numeric; discount_total numeric; net_paid numeric; gross_paid numeric; expected_total numeric; st text; n bigint;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Sales cannot be deleted; cancel instead' USING ERRCODE='23514'; END IF;
             IF TG_OP='INSERT' THEN
               IF NEW.status NOT IN ('draft','pending') OR NEW.confirmed_at IS NOT NULL THEN RAISE EXCEPTION 'Start a draft or pending sale' USING ERRCODE='23514'; END IF;
               IF NEW.cash_register_session_id IS NOT NULL THEN
                  PERFORM 1 FROM app.cash_register_sessions cs WHERE cs.id=NEW.cash_register_session_id AND cs.closed_at IS NULL AND NOT EXISTS(SELECT 1 FROM app.cash_register_closures cc WHERE cc.cash_register_session_id=cs.id) FOR UPDATE;
                  IF NOT FOUND THEN RAISE EXCEPTION 'Sale requires open cash session' USING ERRCODE='23514'; END IF;
               END IF;
               RETURN NEW;
             END IF;
             IF NEW.id<>OLD.id OR NEW.business_id<>OLD.business_id OR NEW.created_at<>OLD.created_at THEN RAISE EXCEPTION 'Sale identity cannot change' USING ERRCODE='23514'; END IF;
             IF OLD.status IN ('completed','cancelled') THEN RAISE EXCEPTION 'Terminal sale is immutable' USING ERRCODE='23514'; END IF;
             IF OLD.status='confirmed' AND (NEW.buyer_id,NEW.created_by,NEW.channel,NEW.fulfillment_type,NEW.currency,NEW.subtotal,NEW.delivery_fee,NEW.discount,NEW.tax_total,NEW.courier_fee,NEW.platform_fee,NEW.delivery_subsidy,NEW.cash_register_session_id,NEW.confirmed_at) IS DISTINCT FROM (OLD.buyer_id,OLD.created_by,OLD.channel,OLD.fulfillment_type,OLD.currency,OLD.subtotal,OLD.delivery_fee,OLD.discount,OLD.tax_total,OLD.courier_fee,OLD.platform_fee,OLD.delivery_subsidy,OLD.cash_register_session_id,OLD.confirmed_at) THEN RAISE EXCEPTION 'Confirmed amounts and sale attributes are immutable' USING ERRCODE='23514'; END IF;
             IF NEW.status IS DISTINCT FROM OLD.status AND NOT ((OLD.status='draft' AND NEW.status IN ('pending','confirmed','cancelled')) OR (OLD.status='pending' AND NEW.status IN ('confirmed','cancelled')) OR (OLD.status='confirmed' AND NEW.status IN ('completed','cancelled'))) THEN RAISE EXCEPTION 'Invalid sale transition' USING ERRCODE='23514'; END IF;
             IF OLD.status IN ('draft','pending') AND NEW.status='confirmed' THEN
                SELECT count(*),coalesce(sum(line_total),0) INTO n,item_subtotal FROM app.sale_items WHERE sale_id=NEW.id;
                SELECT coalesce(sum(amount),0) INTO discount_total FROM app.sale_discounts WHERE sale_id=NEW.id;
                IF n=0 OR NEW.subtotal<>item_subtotal OR NEW.discount<>discount_total THEN RAISE EXCEPTION 'Sale subtotal or discount does not match detail' USING ERRCODE='23514'; END IF;
                IF NEW.fulfillment_type='delivery' AND NOT EXISTS(SELECT 1 FROM app.sale_addresses WHERE sale_id=NEW.id) THEN RAISE EXCEPTION 'Delivery requires address snapshot' USING ERRCODE='23514'; END IF;
                IF NEW.fulfillment_type<>'immediate' AND NOT EXISTS(SELECT 1 FROM app.sale_fulfillments WHERE sale_id=NEW.id AND type=NEW.fulfillment_type) THEN RAISE EXCEPTION 'Fulfillment required' USING ERRCODE='23514'; END IF;
                IF NEW.fulfillment_type='immediate' AND EXISTS(SELECT 1 FROM app.sale_fulfillments WHERE sale_id=NEW.id) THEN RAISE EXCEPTION 'Immediate sale has no delivery or pickup' USING ERRCODE='23514'; END IF;
                IF NEW.channel='pos' THEN
                  PERFORM 1 FROM app.cash_register_sessions cs WHERE cs.id=NEW.cash_register_session_id AND cs.closed_at IS NULL AND NOT EXISTS(SELECT 1 FROM app.cash_register_closures cc WHERE cc.cash_register_session_id=cs.id) FOR UPDATE;
                  IF NOT FOUND THEN RAISE EXCEPTION 'POS confirmation requires open cash session' USING ERRCODE='23514'; END IF;
                END IF;
             END IF;
             IF NEW.status IN ('completed','cancelled') THEN
               SELECT coalesce(sum(amount),0) INTO gross_paid FROM app.payments WHERE sale_id=NEW.id AND status='succeeded';
               SELECT gross_paid-coalesce(sum(r.amount),0) INTO net_paid FROM app.payment_refunds r JOIN app.payments p ON p.id=r.payment_id WHERE p.sale_id=NEW.id AND r.status='succeeded';
               IF EXISTS(SELECT 1 FROM app.payments WHERE sale_id=NEW.id AND status='pending') THEN RAISE EXCEPTION 'Resolve pending payments first' USING ERRCODE='23514'; END IF;
               IF EXISTS(SELECT 1 FROM app.inventory_reservations WHERE sale_id=NEW.id AND status='active') THEN RAISE EXCEPTION 'Release or consume active reservations first' USING ERRCODE='23514'; END IF;
               expected_total:=NEW.subtotal+NEW.delivery_fee+NEW.tax_total-NEW.discount;
               IF NEW.status='completed' THEN
                 IF EXISTS(SELECT 1 FROM app.payments p JOIN app.payment_methods pm ON pm.id=p.payment_method_id WHERE p.sale_id=NEW.id AND p.status='succeeded' AND pm.code='cash' AND NEW.fulfillment_type='delivery' AND NOT EXISTS(SELECT 1 FROM app.cash_movements cm WHERE cm.payment_id=p.id AND cm.type='collection')) THEN RAISE EXCEPTION 'Courier cash posting required' USING ERRCODE='23514'; END IF;
                 IF net_paid<>expected_total THEN RAISE EXCEPTION 'Sale not fully paid' USING ERRCODE='23514'; END IF;
                 IF NEW.fulfillment_type<>'immediate' AND NOT EXISTS(SELECT 1 FROM app.sale_fulfillments WHERE sale_id=NEW.id AND status='fulfilled') THEN RAISE EXCEPTION 'Fulfillment not completed' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.sale_items i WHERE i.sale_id=NEW.id AND i.quantity<>-(SELECT coalesce(sum(m.quantity_delta),0) FROM app.inventory_movements m WHERE m.sale_item_id=i.id AND m.movement_type IN ('sale','return_in'))) THEN RAISE EXCEPTION 'Inventory deduction differs from sale lines' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.payments p JOIN app.payment_methods pm ON pm.id=p.payment_method_id WHERE p.sale_id=NEW.id AND p.status='succeeded' AND ((pm.code='store_credit' AND NOT EXISTS(SELECT 1 FROM app.store_credit_movements cm WHERE cm.payment_id=p.id AND cm.type='charge')) OR (pm.code='cash' AND NEW.channel='pos' AND NOT EXISTS(SELECT 1 FROM app.cash_register_movements cm WHERE cm.payment_id=p.id AND cm.movement_type='sale')))) THEN RAISE EXCEPTION 'Missing cash or credit posting' USING ERRCODE='23514'; END IF;
               ELSE
                 -- ADR-006 §3: la devolución pedida a la pasarela cuenta; se confirma después, como hoy.
                 SELECT net_paid-coalesce(sum(r.amount),0) INTO net_paid FROM app.payment_refunds r JOIN app.payments p ON p.id=r.payment_id WHERE p.sale_id=NEW.id AND r.status='pending';
                 IF net_paid<>0 THEN RAISE EXCEPTION 'Refund captured payments before cancellation' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.payment_refunds r JOIN app.payments p ON p.id=r.payment_id JOIN app.payment_methods pm ON pm.id=p.payment_method_id WHERE p.sale_id=NEW.id AND r.status='succeeded' AND ((pm.code='store_credit' AND NOT EXISTS(SELECT 1 FROM app.store_credit_movements cm WHERE cm.refund_id=r.id AND cm.type='reversal')) OR (pm.code='cash' AND NEW.channel='pos' AND NOT EXISTS(SELECT 1 FROM app.cash_register_movements cm WHERE cm.refund_id=r.id AND cm.movement_type='refund')))) THEN RAISE EXCEPTION 'Post refund reversal before cancellation' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.sale_items i WHERE i.sale_id=NEW.id AND (SELECT coalesce(sum(m.quantity_delta),0) FROM app.inventory_movements m WHERE m.sale_item_id=i.id AND m.movement_type IN ('sale','return_in'))<>0) THEN RAISE EXCEPTION 'Reverse inventory before cancellation' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.sale_fulfillments WHERE sale_id=NEW.id AND status NOT IN ('cancelled','failed')) THEN RAISE EXCEPTION 'Cancel or fail fulfillment first' USING ERRCODE='23514'; END IF;
               END IF;
             END IF;
             RETURN NEW;
            END;
            $$;
            CREATE OR REPLACE FUNCTION app.guard_payment_refund() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE paid numeric; used numeric; sid bigint; pst text; st text;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Refund history cannot be deleted' USING ERRCODE='23514'; END IF;
             IF TG_OP='UPDATE' AND (OLD.status<>'pending' OR (to_jsonb(NEW)-ARRAY['status','provider_refund_id','confirmed_at']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['status','provider_refund_id','confirmed_at'])) THEN RAISE EXCEPTION 'Invalid refund modification' USING ERRCODE='23514'; END IF;
             SELECT sale_id INTO sid FROM app.payments WHERE id=NEW.payment_id;
             -- La devolución en curso de una venta ya cancelada se confirma o se rechaza; no nace otra.
             SELECT status INTO st FROM app.sales WHERE id=sid FOR UPDATE;
             SELECT amount,status INTO paid,pst FROM app.payments WHERE id=NEW.payment_id FOR UPDATE;
             IF NEW.return_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM app.returns WHERE id=NEW.return_id AND sale_id=sid AND status IN ('approved','completed')) THEN RAISE EXCEPTION 'Refund return scope mismatch' USING ERRCODE='23514'; END IF;
             IF pst IS DISTINCT FROM 'succeeded' OR (st='cancelled' AND TG_OP='INSERT') THEN RAISE EXCEPTION 'Refund requires a captured payment' USING ERRCODE='23514'; END IF;
             SELECT coalesce(sum(amount),0) INTO used FROM app.payment_refunds WHERE payment_id=NEW.payment_id AND id<>NEW.id AND status IN ('pending','succeeded');
             IF NEW.status IN ('pending','succeeded') AND used+NEW.amount>paid THEN RAISE EXCEPTION 'Refund exceeds original payment amount' USING ERRCODE='23514'; END IF;
             RETURN NEW;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.guard_sale() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE item_subtotal numeric; discount_total numeric; net_paid numeric; gross_paid numeric; expected_total numeric; st text; n bigint;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Sales cannot be deleted; cancel instead' USING ERRCODE='23514'; END IF;
             IF TG_OP='INSERT' THEN
               IF NEW.status NOT IN ('draft','pending') OR NEW.confirmed_at IS NOT NULL THEN RAISE EXCEPTION 'Start a draft or pending sale' USING ERRCODE='23514'; END IF;
               IF NEW.cash_register_session_id IS NOT NULL THEN
                  PERFORM 1 FROM app.cash_register_sessions cs WHERE cs.id=NEW.cash_register_session_id AND cs.closed_at IS NULL AND NOT EXISTS(SELECT 1 FROM app.cash_register_closures cc WHERE cc.cash_register_session_id=cs.id) FOR UPDATE;
                  IF NOT FOUND THEN RAISE EXCEPTION 'Sale requires open cash session' USING ERRCODE='23514'; END IF;
               END IF;
               RETURN NEW;
             END IF;
             IF NEW.id<>OLD.id OR NEW.business_id<>OLD.business_id OR NEW.created_at<>OLD.created_at THEN RAISE EXCEPTION 'Sale identity cannot change' USING ERRCODE='23514'; END IF;
             IF OLD.status IN ('completed','cancelled') THEN RAISE EXCEPTION 'Terminal sale is immutable' USING ERRCODE='23514'; END IF;
             IF OLD.status='confirmed' AND (NEW.buyer_id,NEW.created_by,NEW.channel,NEW.fulfillment_type,NEW.currency,NEW.subtotal,NEW.delivery_fee,NEW.discount,NEW.tax_total,NEW.courier_fee,NEW.platform_fee,NEW.delivery_subsidy,NEW.cash_register_session_id,NEW.confirmed_at) IS DISTINCT FROM (OLD.buyer_id,OLD.created_by,OLD.channel,OLD.fulfillment_type,OLD.currency,OLD.subtotal,OLD.delivery_fee,OLD.discount,OLD.tax_total,OLD.courier_fee,OLD.platform_fee,OLD.delivery_subsidy,OLD.cash_register_session_id,OLD.confirmed_at) THEN RAISE EXCEPTION 'Confirmed amounts and sale attributes are immutable' USING ERRCODE='23514'; END IF;
             IF NEW.status IS DISTINCT FROM OLD.status AND NOT ((OLD.status='draft' AND NEW.status IN ('pending','confirmed','cancelled')) OR (OLD.status='pending' AND NEW.status IN ('confirmed','cancelled')) OR (OLD.status='confirmed' AND NEW.status IN ('completed','cancelled'))) THEN RAISE EXCEPTION 'Invalid sale transition' USING ERRCODE='23514'; END IF;
             IF OLD.status IN ('draft','pending') AND NEW.status='confirmed' THEN
                SELECT count(*),coalesce(sum(line_total),0) INTO n,item_subtotal FROM app.sale_items WHERE sale_id=NEW.id;
                SELECT coalesce(sum(amount),0) INTO discount_total FROM app.sale_discounts WHERE sale_id=NEW.id;
                IF n=0 OR NEW.subtotal<>item_subtotal OR NEW.discount<>discount_total THEN RAISE EXCEPTION 'Sale subtotal or discount does not match detail' USING ERRCODE='23514'; END IF;
                IF NEW.fulfillment_type='delivery' AND NOT EXISTS(SELECT 1 FROM app.sale_addresses WHERE sale_id=NEW.id) THEN RAISE EXCEPTION 'Delivery requires address snapshot' USING ERRCODE='23514'; END IF;
                IF NEW.fulfillment_type<>'immediate' AND NOT EXISTS(SELECT 1 FROM app.sale_fulfillments WHERE sale_id=NEW.id AND type=NEW.fulfillment_type) THEN RAISE EXCEPTION 'Fulfillment required' USING ERRCODE='23514'; END IF;
                IF NEW.fulfillment_type='immediate' AND EXISTS(SELECT 1 FROM app.sale_fulfillments WHERE sale_id=NEW.id) THEN RAISE EXCEPTION 'Immediate sale has no delivery or pickup' USING ERRCODE='23514'; END IF;
                IF NEW.channel='pos' THEN
                  PERFORM 1 FROM app.cash_register_sessions cs WHERE cs.id=NEW.cash_register_session_id AND cs.closed_at IS NULL AND NOT EXISTS(SELECT 1 FROM app.cash_register_closures cc WHERE cc.cash_register_session_id=cs.id) FOR UPDATE;
                  IF NOT FOUND THEN RAISE EXCEPTION 'POS confirmation requires open cash session' USING ERRCODE='23514'; END IF;
                END IF;
             END IF;
             IF NEW.status IN ('completed','cancelled') THEN
               SELECT coalesce(sum(amount),0) INTO gross_paid FROM app.payments WHERE sale_id=NEW.id AND status='succeeded';
               SELECT gross_paid-coalesce(sum(r.amount),0) INTO net_paid FROM app.payment_refunds r JOIN app.payments p ON p.id=r.payment_id WHERE p.sale_id=NEW.id AND r.status='succeeded';
               IF EXISTS(SELECT 1 FROM app.payments WHERE sale_id=NEW.id AND status='pending') THEN RAISE EXCEPTION 'Resolve pending payments first' USING ERRCODE='23514'; END IF;
               IF EXISTS(SELECT 1 FROM app.inventory_reservations WHERE sale_id=NEW.id AND status='active') THEN RAISE EXCEPTION 'Release or consume active reservations first' USING ERRCODE='23514'; END IF;
               expected_total:=NEW.subtotal+NEW.delivery_fee+NEW.tax_total-NEW.discount;
               IF NEW.status='completed' THEN
                 IF EXISTS(SELECT 1 FROM app.payments p JOIN app.payment_methods pm ON pm.id=p.payment_method_id WHERE p.sale_id=NEW.id AND p.status='succeeded' AND pm.code='cash' AND NEW.fulfillment_type='delivery' AND NOT EXISTS(SELECT 1 FROM app.cash_movements cm WHERE cm.payment_id=p.id AND cm.type='collection')) THEN RAISE EXCEPTION 'Courier cash posting required' USING ERRCODE='23514'; END IF;
                 IF net_paid<>expected_total THEN RAISE EXCEPTION 'Sale not fully paid' USING ERRCODE='23514'; END IF;
                 IF NEW.fulfillment_type<>'immediate' AND NOT EXISTS(SELECT 1 FROM app.sale_fulfillments WHERE sale_id=NEW.id AND status='fulfilled') THEN RAISE EXCEPTION 'Fulfillment not completed' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.sale_items i WHERE i.sale_id=NEW.id AND i.quantity<>-(SELECT coalesce(sum(m.quantity_delta),0) FROM app.inventory_movements m WHERE m.sale_item_id=i.id AND m.movement_type IN ('sale','return_in'))) THEN RAISE EXCEPTION 'Inventory deduction differs from sale lines' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.payments p JOIN app.payment_methods pm ON pm.id=p.payment_method_id WHERE p.sale_id=NEW.id AND p.status='succeeded' AND ((pm.code='store_credit' AND NOT EXISTS(SELECT 1 FROM app.store_credit_movements cm WHERE cm.payment_id=p.id AND cm.type='charge')) OR (pm.code='cash' AND NEW.channel='pos' AND NOT EXISTS(SELECT 1 FROM app.cash_register_movements cm WHERE cm.payment_id=p.id AND cm.movement_type='sale')))) THEN RAISE EXCEPTION 'Missing cash or credit posting' USING ERRCODE='23514'; END IF;
               ELSE
                 IF net_paid<>0 THEN RAISE EXCEPTION 'Refund captured payments before cancellation' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.payment_refunds r JOIN app.payments p ON p.id=r.payment_id JOIN app.payment_methods pm ON pm.id=p.payment_method_id WHERE p.sale_id=NEW.id AND r.status='succeeded' AND ((pm.code='store_credit' AND NOT EXISTS(SELECT 1 FROM app.store_credit_movements cm WHERE cm.refund_id=r.id AND cm.type='reversal')) OR (pm.code='cash' AND NEW.channel='pos' AND NOT EXISTS(SELECT 1 FROM app.cash_register_movements cm WHERE cm.refund_id=r.id AND cm.movement_type='refund')))) THEN RAISE EXCEPTION 'Post refund reversal before cancellation' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.sale_items i WHERE i.sale_id=NEW.id AND (SELECT coalesce(sum(m.quantity_delta),0) FROM app.inventory_movements m WHERE m.sale_item_id=i.id AND m.movement_type IN ('sale','return_in'))<>0) THEN RAISE EXCEPTION 'Reverse inventory before cancellation' USING ERRCODE='23514'; END IF;
                 IF EXISTS(SELECT 1 FROM app.sale_fulfillments WHERE sale_id=NEW.id AND status NOT IN ('cancelled','failed')) THEN RAISE EXCEPTION 'Cancel or fail fulfillment first' USING ERRCODE='23514'; END IF;
               END IF;
             END IF;
             RETURN NEW;
            END;
            $$;
            CREATE OR REPLACE FUNCTION app.guard_payment_refund() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE paid numeric; used numeric; sid bigint; pst text; st text;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Refund history cannot be deleted' USING ERRCODE='23514'; END IF;
             IF TG_OP='UPDATE' AND (OLD.status<>'pending' OR (to_jsonb(NEW)-ARRAY['status','provider_refund_id','confirmed_at']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['status','provider_refund_id','confirmed_at'])) THEN RAISE EXCEPTION 'Invalid refund modification' USING ERRCODE='23514'; END IF;
             SELECT sale_id INTO sid FROM app.payments WHERE id=NEW.payment_id;
             SELECT status INTO st FROM app.sales WHERE id=sid FOR UPDATE;
             SELECT amount,status INTO paid,pst FROM app.payments WHERE id=NEW.payment_id FOR UPDATE;
             IF NEW.return_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM app.returns WHERE id=NEW.return_id AND sale_id=sid AND status IN ('approved','completed')) THEN RAISE EXCEPTION 'Refund return scope mismatch' USING ERRCODE='23514'; END IF;
             IF pst IS DISTINCT FROM 'succeeded' OR st='cancelled' THEN RAISE EXCEPTION 'Refund requires a captured payment' USING ERRCODE='23514'; END IF;
             SELECT coalesce(sum(amount),0) INTO used FROM app.payment_refunds WHERE payment_id=NEW.payment_id AND id<>NEW.id AND status IN ('pending','succeeded');
             IF NEW.status IN ('pending','succeeded') AND used+NEW.amount>paid THEN RAISE EXCEPTION 'Refund exceeds original payment amount' USING ERRCODE='23514'; END IF;
             RETURN NEW;
            END;
            $$;
            SQL);
    }
};
