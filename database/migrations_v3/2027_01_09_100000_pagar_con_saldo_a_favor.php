<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Pagar con el saldo a favor: un medio propio, el uso ligado al pago y el reverso al cancelar.
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared(self::MEDIO);
        $db->unprepared(self::LIBRO);
        $db->unprepared(self::GUARDIA_DEL_LIBRO);
        $db->unprepared(self::GUARDIA_DEL_PAGO);
        $db->unprepared(self::GUARDIAS_DE_VENTA_Y_DEVOLUCION);
    }

    private const MEDIO = <<<'SQL'
        -- Un medio de pago más, que nunca se lista en la app: lo pone el servidor al usar el saldo.
        ALTER TABLE app.payment_methods DROP CONSTRAINT IF EXISTS ck_payment_methods_code_values;
        ALTER TABLE app.payment_methods ADD CONSTRAINT ck_payment_methods_code_values CHECK (code = ANY (ARRAY[
            'cash','credit_card','debit_card','bank_transfer','qr','mobile_money','store_credit','card_terminal','customer_balance']));
        INSERT INTO app.payment_methods (id, name, status, code, only_testers)
            VALUES (9, 'Saldo a favor', 1, 'customer_balance', false)
            ON CONFLICT (code) DO NOTHING;
        SQL;

    private const LIBRO = <<<'SQL'
        -- El uso apunta al pago capturado con el saldo: así la venta y el libro cuadran peso a peso.
        ALTER TABLE app.customer_balance_movements ADD COLUMN IF NOT EXISTS payment_id bigint
            REFERENCES app.payments(id) ON DELETE RESTRICT;
        ALTER TABLE app.customer_balance_movements DROP CONSTRAINT IF EXISTS uq_customer_balance_movements_payment;
        ALTER TABLE app.customer_balance_movements ADD CONSTRAINT uq_customer_balance_movements_payment UNIQUE (payment_id);
        ALTER TABLE app.customer_balance_movements DROP CONSTRAINT IF EXISTS ck_customer_balance_movements_type;
        ALTER TABLE app.customer_balance_movements ADD CONSTRAINT ck_customer_balance_movements_type CHECK (
            (type = 'abono' AND amount > 0 AND return_id IS NOT NULL AND refund_id IS NOT NULL AND payment_id IS NULL)
            OR (type = 'uso' AND amount < 0 AND sale_id IS NOT NULL AND payment_id IS NOT NULL)
            OR (type = 'reverso' AND reverses_id IS NOT NULL AND payment_id IS NULL)
            OR (type = 'ajuste' AND notes IS NOT NULL AND created_by IS NOT NULL AND payment_id IS NULL));
        SQL;

    private const GUARDIA_DEL_LIBRO = <<<'SQL'
        -- El uso calza con su pago y con el dueño del saldo; el reverso de una cancelación, con su reembolso.
        CREATE OR REPLACE FUNCTION app.guard_customer_balance_movement() RETURNS trigger LANGUAGE plpgsql
        SET search_path = pg_catalog, app AS $$
        DECLARE saldo numeric; negocio bigint; dueno bigint;
        BEGIN
         IF TG_OP <> 'INSERT' THEN RAISE EXCEPTION 'Customer balance history is immutable' USING ERRCODE = '23514'; END IF;
         SELECT business_id, user_id INTO negocio, dueno FROM app.customer_balances WHERE id = NEW.customer_balance_id FOR UPDATE;
         SELECT coalesce(sum(amount), 0) INTO saldo FROM app.customer_balance_movements WHERE customer_balance_id = NEW.customer_balance_id;
         IF saldo + NEW.amount < 0 THEN RAISE EXCEPTION 'Customer balance cannot go negative' USING ERRCODE = '23514'; END IF;
         IF NEW.type = 'abono' AND NOT EXISTS(SELECT 1 FROM app.payment_refunds r JOIN app.returns rt ON rt.id = r.return_id
             WHERE r.id = NEW.refund_id AND r.return_id = NEW.return_id AND r.status = 'succeeded' AND r.amount = NEW.amount
             AND rt.business_id = negocio) THEN
           RAISE EXCEPTION 'Balance credit must match its refund' USING ERRCODE = '23514';
         END IF;
         IF NEW.type = 'reverso' AND NOT EXISTS(SELECT 1 FROM app.customer_balance_movements m WHERE m.id = NEW.reverses_id
             AND m.customer_balance_id = NEW.customer_balance_id AND m.amount = -NEW.amount AND m.type <> 'reverso') THEN
           RAISE EXCEPTION 'Balance reversal must mirror its movement' USING ERRCODE = '23514';
         END IF;
         IF NEW.type = 'reverso' AND NEW.refund_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM app.payment_refunds r
             JOIN app.customer_balance_movements m ON m.payment_id = r.payment_id
             WHERE r.id = NEW.refund_id AND m.id = NEW.reverses_id AND r.status = 'succeeded' AND r.amount = NEW.amount) THEN
           RAISE EXCEPTION 'Balance reversal must match the refund of its payment' USING ERRCODE = '23514';
         END IF;
         IF NEW.type = 'uso' AND NOT EXISTS(SELECT 1 FROM app.sales s WHERE s.id = NEW.sale_id AND s.business_id = negocio) THEN
           RAISE EXCEPTION 'Balance used outside its store' USING ERRCODE = '23514';
         END IF;
         IF NEW.type = 'uso' AND NOT EXISTS(SELECT 1 FROM app.payments p JOIN app.payment_methods pm ON pm.id = p.payment_method_id
             JOIN app.sales s ON s.id = p.sale_id JOIN app.buyers b ON b.id = s.buyer_id
             WHERE p.id = NEW.payment_id AND p.sale_id = NEW.sale_id AND p.status = 'succeeded'
             AND pm.code = 'customer_balance' AND p.amount = -NEW.amount AND b.user_id = dueno) THEN
           RAISE EXCEPTION 'Balance use must match its payment and owner' USING ERRCODE = '23514';
         END IF;
         RETURN NEW;
        END;
        $$;
        SQL;

    private const GUARDIA_DEL_PAGO = <<<'SQL'
        -- El saldo, como el fiado, se captura al pedir: la plata ya está en VeciPa'Ya.
        CREATE OR REPLACE FUNCTION app.guard_payment() RETURNS trigger LANGUAGE plpgsql
        SET search_path TO 'pg_catalog', 'app' AS $$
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
           IF st<>'confirmed' AND NOT (st IN ('draft','pending') AND (method_code IN ('store_credit','customer_balance') OR NEW.payment_transaction_id IS NOT NULL)) THEN RAISE EXCEPTION 'Confirm final sale price before payment capture' USING ERRCODE='23514'; END IF;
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
        SQL;

    private const GUARDIAS_DE_VENTA_Y_DEVOLUCION = <<<'SQL'
        -- Aparte de guard_sale: entregada exige el uso del saldo; cancelada, que el saldo volvió.
        CREATE OR REPLACE FUNCTION app.guard_sale_customer_balance() RETURNS trigger LANGUAGE plpgsql
        SET search_path = pg_catalog, app AS $$
        BEGIN
         IF NEW.status = 'completed' AND OLD.status <> 'completed' AND EXISTS(SELECT 1 FROM app.payments p
             JOIN app.payment_methods pm ON pm.id = p.payment_method_id
             WHERE p.sale_id = NEW.id AND p.status = 'succeeded' AND pm.code = 'customer_balance'
             AND NOT EXISTS(SELECT 1 FROM app.customer_balance_movements m WHERE m.payment_id = p.id AND m.type = 'uso')) THEN
           RAISE EXCEPTION 'Missing customer balance posting' USING ERRCODE = '23514';
         END IF;
         IF NEW.status = 'cancelled' AND OLD.status <> 'cancelled' AND EXISTS(SELECT 1 FROM app.payment_refunds r
             JOIN app.payments p ON p.id = r.payment_id JOIN app.payment_methods pm ON pm.id = p.payment_method_id
             WHERE p.sale_id = NEW.id AND r.status = 'succeeded' AND pm.code = 'customer_balance'
             AND NOT EXISTS(SELECT 1 FROM app.customer_balance_movements m WHERE m.refund_id = r.id)) THEN
           RAISE EXCEPTION 'Return the customer balance before cancellation' USING ERRCODE = '23514';
         END IF;
         RETURN NEW;
        END;
        $$;
        DROP TRIGGER IF EXISTS trg_sales_customer_balance ON app.sales;
        CREATE TRIGGER trg_sales_customer_balance BEFORE UPDATE ON app.sales
            FOR EACH ROW EXECUTE FUNCTION app.guard_sale_customer_balance();

        -- Lo devuelto de un pedido pagado con saldo vuelve al saldo antes de cerrar la devolución.
        CREATE OR REPLACE FUNCTION app.guard_return_customer_balance() RETURNS trigger LANGUAGE plpgsql
        SET search_path = pg_catalog, app AS $$
        BEGIN
         IF NEW.status = 'completed' AND OLD.status <> 'completed' AND EXISTS(SELECT 1 FROM app.payment_refunds r
             JOIN app.payments p ON p.id = r.payment_id JOIN app.payment_methods pm ON pm.id = p.payment_method_id
             WHERE r.return_id = NEW.id AND r.status = 'succeeded' AND pm.code = 'customer_balance'
             AND NOT EXISTS(SELECT 1 FROM app.customer_balance_movements m WHERE m.refund_id = r.id)) THEN
           RAISE EXCEPTION 'Return refund posting pending' USING ERRCODE = '23514';
         END IF;
         RETURN NEW;
        END;
        $$;
        DROP TRIGGER IF EXISTS trg_returns_customer_balance ON app.returns;
        CREATE TRIGGER trg_returns_customer_balance BEFORE UPDATE ON app.returns
            FOR EACH ROW EXECUTE FUNCTION app.guard_return_customer_balance();
        SQL;

    public function down(): void
    {
        // Nada se borra: el medio se apaga y las guardias nuevas se sueltan; el libro queda como está.
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_returns_customer_balance ON app.returns;
            DROP FUNCTION IF EXISTS app.guard_return_customer_balance();
            DROP TRIGGER IF EXISTS trg_sales_customer_balance ON app.sales;
            DROP FUNCTION IF EXISTS app.guard_sale_customer_balance();
            UPDATE app.payment_methods SET status = 0 WHERE code = 'customer_balance';
            SQL);
    }
};
