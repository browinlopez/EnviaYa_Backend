<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // ADR-006 §2 y §4: el fiado y el cobro que la pasarela ya confirmó cuentan al pedir, no al aceptar.
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.guard_payment() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE st text; sale_total numeric; already_paid numeric; method_code text;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Payment history cannot be deleted' USING ERRCODE='23514'; END IF;
             SELECT status,total INTO st,sale_total FROM app.sales WHERE id=NEW.sale_id FOR UPDATE;
             IF NOT FOUND OR st IN ('completed','cancelled') THEN RAISE EXCEPTION 'Sale not payable' USING ERRCODE='23514'; END IF;
             IF TG_OP='UPDATE' THEN
              IF OLD.status<>'pending' OR (to_jsonb(NEW)-ARRAY['status','paid_at','updated_at','provider_payment_id','payment_transaction_id','gateway_fee','cash_tendered']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['status','paid_at','updated_at','provider_payment_id','payment_transaction_id','gateway_fee','cash_tendered']) THEN RAISE EXCEPTION 'Payment identity or terminal result is immutable' USING ERRCODE='23514'; END IF;
             END IF;
             IF NEW.status='succeeded' THEN
               SELECT code INTO method_code FROM app.payment_methods WHERE id=NEW.payment_method_id;
               -- ADR-006: el fiado y lo que la pasarela ya confirmó se capturan con la venta aún abierta.
               IF st<>'confirmed' AND NOT (st IN ('draft','pending') AND (method_code='store_credit' OR NEW.payment_transaction_id IS NOT NULL)) THEN RAISE EXCEPTION 'Confirm final sale price before payment capture' USING ERRCODE='23514'; END IF;
               SELECT coalesce(sum(amount),0) INTO already_paid FROM app.payments WHERE sale_id=NEW.sale_id AND status='succeeded' AND id<>NEW.id;
               SELECT already_paid-coalesce(sum(r.amount),0) INTO already_paid FROM app.payment_refunds r JOIN app.payments p ON p.id=r.payment_id WHERE p.sale_id=NEW.sale_id AND r.status='succeeded';
               IF already_paid+NEW.amount>sale_total THEN RAISE EXCEPTION 'Capture exceeds outstanding sale total' USING ERRCODE='23514'; END IF;
               IF NEW.payment_transaction_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM app.payment_transactions pt WHERE pt.id=NEW.payment_transaction_id AND pt.status='succeeded' AND pt.amount=NEW.amount) THEN RAISE EXCEPTION 'Provider transaction is not successful or amount differs' USING ERRCODE='23514'; END IF;
               IF method_code<>'cash' AND NEW.cash_tendered IS NOT NULL THEN RAISE EXCEPTION 'Cash tendered only for cash method' USING ERRCODE='23514'; END IF;
               IF NEW.payment_intent_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM app.payment_intents pi WHERE pi.id=NEW.payment_intent_id AND pi.provider=NEW.provider) THEN RAISE EXCEPTION 'Payment provider mismatch' USING ERRCODE='23514'; END IF;
             END IF;
             RETURN NEW;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app.guard_payment() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,app AS $$
            DECLARE st text; sale_total numeric; already_paid numeric; method_code text;
            BEGIN
             IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Payment history cannot be deleted' USING ERRCODE='23514'; END IF;
             SELECT status,total INTO st,sale_total FROM app.sales WHERE id=NEW.sale_id FOR UPDATE;
             IF NOT FOUND OR st IN ('completed','cancelled') THEN RAISE EXCEPTION 'Sale not payable' USING ERRCODE='23514'; END IF;
             IF TG_OP='UPDATE' THEN
              IF OLD.status<>'pending' OR (to_jsonb(NEW)-ARRAY['status','paid_at','updated_at','provider_payment_id','payment_transaction_id','gateway_fee','cash_tendered']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['status','paid_at','updated_at','provider_payment_id','payment_transaction_id','gateway_fee','cash_tendered']) THEN RAISE EXCEPTION 'Payment identity or terminal result is immutable' USING ERRCODE='23514'; END IF;
             END IF;
             IF NEW.status='succeeded' THEN
               IF st<>'confirmed' THEN RAISE EXCEPTION 'Confirm final sale price before payment capture' USING ERRCODE='23514'; END IF;
               SELECT coalesce(sum(amount),0) INTO already_paid FROM app.payments WHERE sale_id=NEW.sale_id AND status='succeeded' AND id<>NEW.id;
               SELECT already_paid-coalesce(sum(r.amount),0) INTO already_paid FROM app.payment_refunds r JOIN app.payments p ON p.id=r.payment_id WHERE p.sale_id=NEW.sale_id AND r.status='succeeded';
               IF already_paid+NEW.amount>sale_total THEN RAISE EXCEPTION 'Capture exceeds outstanding sale total' USING ERRCODE='23514'; END IF;
               IF NEW.payment_transaction_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM app.payment_transactions pt WHERE pt.id=NEW.payment_transaction_id AND pt.status='succeeded' AND pt.amount=NEW.amount) THEN RAISE EXCEPTION 'Provider transaction is not successful or amount differs' USING ERRCODE='23514'; END IF;
               SELECT code INTO method_code FROM app.payment_methods WHERE id=NEW.payment_method_id;
               IF method_code<>'cash' AND NEW.cash_tendered IS NOT NULL THEN RAISE EXCEPTION 'Cash tendered only for cash method' USING ERRCODE='23514'; END IF;
               IF NEW.payment_intent_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM app.payment_intents pi WHERE pi.id=NEW.payment_intent_id AND pi.provider=NEW.provider) THEN RAISE EXCEPTION 'Payment provider mismatch' USING ERRCODE='23514'; END IF;
             END IF;
             RETURN NEW;
            END;
            $$;
            SQL);
    }
};
