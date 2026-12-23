-- Pruebas de integridad de la V3: cada caso prohibido debe fallar y cada caso válido pasar.
-- Corre en una base desechable o de pruebas; todo se deshace con el ROLLBACK final.
-- Uso: psql -X -v ON_ERROR_STOP=1 -v runtime=vecipaya_app -d <base> -f integridad.sql
\if :{?runtime}
\else
\set runtime vecipaya_app
\endif
BEGIN;
SET LOCAL search_path = app, public;

CREATE TEMP TABLE resultado (caso text, ok boolean, detalle text) ON COMMIT DROP;

CREATE FUNCTION pg_temp.rechaza(caso text, sentencia text) RETURNS void
LANGUAGE plpgsql AS $f$
BEGIN
    BEGIN
        EXECUTE sentencia;
    EXCEPTION WHEN others THEN
        INSERT INTO resultado VALUES (caso, true, SQLSTATE || ' ' || SQLERRM);
        RETURN;
    END;
    INSERT INTO resultado VALUES (caso, false, 'la base aceptó lo que debía rechazar');
END;
$f$;

CREATE FUNCTION pg_temp.acepta(caso text, sentencia text) RETURNS void
LANGUAGE plpgsql AS $f$
BEGIN
    BEGIN
        EXECUTE sentencia;
    EXCEPTION WHEN others THEN
        INSERT INTO resultado VALUES (caso, false, SQLSTATE || ' ' || SQLERRM);
        RETURN;
    END;
    INSERT INTO resultado VALUES (caso, true, 'aceptado');
END;
$f$;

-- Datos mínimos: un país, dos negocios de organizaciones distintas, un comprador y un producto.
INSERT INTO countries (id, name, iso_code) VALUES (9001, 'Colombia prueba', 'ZZ');
INSERT INTO organizations (id, legal_name, country_id, tax_id) VALUES
    (9001, 'Tienda A SAS', 9001, '900000001'),
    (9002, 'Tienda B SAS', 9001, '900000002');
INSERT INTO businesses (id, name, organization_id) VALUES
    (9001, 'Tienda A', 9001),
    (9002, 'Tienda B', 9002);
INSERT INTO users (id, name, email) VALUES
    (9001, 'Vecina prueba', 'vecina@example.test'),
    (9002, 'Dueño prueba', 'dueno@example.test');
INSERT INTO buyers (id, user_id) VALUES (9001, 9001);
INSERT INTO products (id, name) VALUES (9001, 'Arroz 500 g');
INSERT INTO business_products (id, business_id, product_id, price) VALUES
    (9001, 9001, 9001, 3000),
    (9002, 9002, 9001, 3100);
INSERT INTO inventory_stocks (business_product_id, unit_code) VALUES (9001, 'unit');
INSERT INTO inventory_movements (business_product_id, movement_type, quantity_delta, event_key)
VALUES (9001, 'opening', 5, 'apertura-9001');
INSERT INTO payment_methods (name, code) VALUES ('Efectivo', 'cash') ON CONFLICT (code) DO NOTHING;

DO $t$ BEGIN
    -- Inventario
    INSERT INTO resultado
    SELECT 'el saldo inicial queda en inventory_stocks', on_hand = 5, 'on_hand = ' || on_hand
    FROM app.inventory_stocks WHERE business_product_id = 9001;
    -- El inventario es control y no candado (#236): sacar más de lo que hay deja el saldo en negativo.
    PERFORM pg_temp.acepta('sacar más de lo que hay deja el saldo en negativo',
        $$INSERT INTO app.inventory_movements (business_product_id, movement_type, quantity_delta, event_key)
          VALUES (9001, 'adjustment_out', -6, 'salida-9001')$$);
    PERFORM pg_temp.rechaza('una entrada con cantidad negativa',
        $$INSERT INTO app.inventory_movements (business_product_id, movement_type, quantity_delta, event_key)
          VALUES (9001, 'adjustment_in', -1, 'entrada-mala-9001')$$);
    PERFORM pg_temp.rechaza('el mismo movimiento dos veces (idempotencia)',
        $$INSERT INTO app.inventory_movements (business_product_id, movement_type, quantity_delta, event_key)
          VALUES (9001, 'opening', 5, 'apertura-9001')$$);
    PERFORM pg_temp.rechaza('editar el kardex',
        $$UPDATE app.inventory_movements SET quantity_delta = 50 WHERE event_key = 'apertura-9001'$$);
END $t$;

-- Ventas y multinegocio
INSERT INTO sales (id, business_id, buyer_id, channel, fulfillment_type)
VALUES (9001, 9001, 9001, 'app', 'pickup');

DO $t$ BEGIN
    PERFORM pg_temp.acepta('una línea con la oferta de su propia tienda',
        $$INSERT INTO app.sale_items (id, sale_id, business_id, business_product_id, product_id, product_name, quantity, unit_price)
          VALUES (9001, 9001, 9001, 9001, 9001, 'Arroz 500 g', 2, 3000)$$);
    PERFORM pg_temp.rechaza('una línea con la oferta de otra tienda',
        $$INSERT INTO app.sale_items (sale_id, business_id, business_product_id, product_id, product_name, quantity, unit_price)
          VALUES (9001, 9001, 9002, 9001, 'Arroz 500 g', 1, 3100)$$);
    PERFORM pg_temp.rechaza('media unidad de un producto por unidad',
        $$INSERT INTO app.sale_items (sale_id, business_id, business_product_id, product_id, product_name, quantity, unit_price)
          VALUES (9001, 9001, 9001, 9001, 'Arroz 500 g', 0.5, 3000)$$);
    PERFORM pg_temp.rechaza('una venta de la app sin comprador',
        $$INSERT INTO app.sales (business_id, channel, fulfillment_type) VALUES (9001, 'app', 'pickup')$$);
    PERFORM pg_temp.rechaza('una venta de mostrador sin turno de caja',
        $$INSERT INTO app.sales (business_id, channel, fulfillment_type) VALUES (9001, 'pos', 'immediate')$$);
END $t$;

-- Pagos
INSERT INTO payments (id, sale_id, business_id, payment_method_id, amount, idempotency_key)
VALUES (9001, 9001, 9001, (SELECT id FROM payment_methods WHERE code = 'cash'), 6000, 'pago-9001');

DO $t$ BEGIN
    PERFORM pg_temp.rechaza('el mismo pago dos veces (misma clave)',
        $$INSERT INTO app.payments (sale_id, business_id, payment_method_id, amount, idempotency_key)
          VALUES (9001, 9001, (SELECT id FROM payment_methods WHERE code = 'cash'), 6000, 'pago-9001')$$);
    PERFORM pg_temp.rechaza('un pago de una venta de otra tienda',
        $$INSERT INTO app.payments (sale_id, business_id, payment_method_id, amount, idempotency_key)
          VALUES (9001, 9002, (SELECT id FROM app.payment_methods WHERE code = 'cash'), 6000, 'pago-ajeno')$$);
    PERFORM pg_temp.rechaza('un pago de cero',
        $$INSERT INTO app.payments (sale_id, business_id, payment_method_id, amount, idempotency_key)
          VALUES (9001, 9001, (SELECT id FROM app.payment_methods WHERE code = 'cash'), 0, 'pago-cero')$$);
    PERFORM pg_temp.rechaza('devolver plata de un pago que no se cobró',
        $$INSERT INTO app.payment_refunds (payment_id, amount, idempotency_key, reason)
          VALUES (9001, 1000, 'reembolso-1', 'prueba')$$);
END $t$;

-- Libro contable
INSERT INTO ledger_accounts (id, code, name, account_type) VALUES
    (9001, 'T-CAJA', 'Caja prueba', 'asset'),
    (9002, 'T-VENTAS', 'Ventas prueba', 'revenue');
INSERT INTO ledger_transactions (id, event_key, description) VALUES (9001, 'asiento-9001', 'Asiento de prueba');
INSERT INTO ledger_entries (ledger_transaction_id, ledger_account_id, currency, debit, credit)
VALUES (9001, 9001, 'COP', 1000, 0);

DO $t$ BEGIN
    PERFORM pg_temp.rechaza('contabilizar un asiento con una sola línea',
        $$UPDATE app.ledger_transactions SET status = 'posted', posted_at = now() WHERE id = 9001$$);
    PERFORM pg_temp.acepta('agregar la contrapartida',
        $$INSERT INTO app.ledger_entries (ledger_transaction_id, ledger_account_id, currency, debit, credit)
          VALUES (9001, 9002, 'COP', 0, 900)$$);
    PERFORM pg_temp.rechaza('contabilizar un asiento descuadrado (1.000 contra 900)',
        $$UPDATE app.ledger_transactions SET status = 'posted', posted_at = now() WHERE id = 9001$$);
    PERFORM pg_temp.rechaza('una línea con débito y crédito a la vez',
        $$INSERT INTO app.ledger_entries (ledger_transaction_id, ledger_account_id, currency, debit, credit)
          VALUES (9001, 9002, 'COP', 100, 100)$$);
END $t$;

-- Conjuntos residenciales
INSERT INTO residential_complexes (id, name) VALUES (9001, 'Conjunto A'), (9002, 'Conjunto B');
INSERT INTO complex_towers (id, complex_id, code) VALUES (9001, 9001, 'T1');

DO $t$ BEGIN
    PERFORM pg_temp.acepta('un apartamento en una torre de su conjunto',
        $$INSERT INTO app.complex_units (complex_id, tower_id, unit_code) VALUES (9001, 9001, '101')$$);
    PERFORM pg_temp.rechaza('un apartamento en una torre de otro conjunto',
        $$INSERT INTO app.complex_units (complex_id, tower_id, unit_code) VALUES (9002, 9001, '102')$$);
END $t$;

-- Caja
INSERT INTO cash_registers (id, business_id, code, name) VALUES (9001, 9001, 'C1', 'Caja 1');
INSERT INTO cash_registers (id, business_id, code, name) VALUES (9002, 9002, 'C1', 'Caja 1');
INSERT INTO cash_register_sessions (cash_register_id, business_id, opened_by) VALUES (9001, 9001, 9002);

DO $t$ BEGIN
    PERFORM pg_temp.rechaza('dos turnos abiertos en la misma caja',
        $$INSERT INTO app.cash_register_sessions (cash_register_id, business_id, opened_by) VALUES (9001, 9001, 9002)$$);
    PERFORM pg_temp.rechaza('un turno de la caja de otra tienda',
        $$INSERT INTO app.cash_register_sessions (cash_register_id, business_id, opened_by) VALUES (9002, 9001, 9002)$$);
END $t$;

-- Permisos del rol de la app: los saldos y los historiales solo los escriben los triggers.
SELECT format('GRANT ALL ON resultado TO %I', :'runtime') \gexec
SELECT format('SET LOCAL ROLE %I', :'runtime') \gexec

DO $t$ BEGIN
    PERFORM pg_temp.acepta('la app registra una entrada y el trigger sube el saldo',
        $$INSERT INTO app.inventory_movements (business_product_id, movement_type, quantity_delta, event_key)
          VALUES (9001, 'adjustment_in', 1, 'entrada-app-9001')$$);
    PERFORM pg_temp.rechaza('la app escribe el saldo de inventario a mano',
        $$UPDATE app.inventory_stocks SET on_hand = 999 WHERE business_product_id = 9001$$);
    PERFORM pg_temp.rechaza('la app escribe el historial de estados de una venta',
        $$INSERT INTO app.sale_status_history (sale_id, status) VALUES (9001, 'completed')$$);
    PERFORM pg_temp.rechaza('la app cambia el catálogo de roles',
        $$UPDATE app.roles SET name = name$$);
    PERFORM pg_temp.rechaza('la app borra auditoría',
        $$DELETE FROM audit.audits$$);
END $t$;

RESET ROLE;
INSERT INTO resultado
SELECT 'el saldo quedó en 0 sin escribirlo a mano', on_hand = 0, 'on_hand = ' || on_hand
FROM app.inventory_stocks WHERE business_product_id = 9001;

-- Mostrador, pedidos y ajustes de salida pasan con saldo negativo; el lote vencido sigue frenando.
INSERT INTO sales (id, business_id, buyer_id, channel, fulfillment_type)
VALUES (9003, 9001, 9001, 'app', 'pickup');
INSERT INTO sale_items (id, sale_id, business_id, business_product_id, product_id, product_name, quantity, unit_price)
VALUES (9003, 9003, 9001, 9001, 9001, 'Arroz 500 g', 50, 3000);
INSERT INTO sales (id, business_id, created_by, channel, fulfillment_type, cash_register_session_id)
VALUES (9004, 9001, 9002, 'pos', 'immediate',
        (SELECT id FROM cash_register_sessions WHERE cash_register_id = 9001 AND closed_at IS NULL));
INSERT INTO sale_items (id, sale_id, business_id, business_product_id, product_id, product_name, quantity, unit_price)
VALUES (9004, 9004, 9001, 9001, 9001, 'Arroz 500 g', 10, 3000);
UPDATE sales SET subtotal = 30000, status = 'confirmed', confirmed_at = now() WHERE id = 9004;

DO $t$ BEGIN
    PERFORM pg_temp.acepta('la app aparta más de lo que hay (como hoy, el saldo puede quedar negativo)',
        $$INSERT INTO app.inventory_reservations (business_product_id, sale_id, sale_item_id, business_id, product_id, quantity, expires_at)
          VALUES (9001, 9003, 9003, 9001, 9001, 50, now() + interval '1 day')$$);
    PERFORM pg_temp.rechaza('apartar más que la línea de la venta',
        $$INSERT INTO app.inventory_reservations (business_product_id, sale_id, sale_item_id, business_id, product_id, quantity, expires_at)
          VALUES (9001, 9003, 9003, 9001, 9001, 1, now() + interval '1 day')$$);
    PERFORM pg_temp.acepta('el mostrador vende más de lo que hay (saldo negativo)',
        $$INSERT INTO app.inventory_movements (business_product_id, sale_item_id, movement_type, quantity_delta, event_key)
          VALUES (9001, 9004, 'sale', -10, 'mostrador-9004')$$);
    PERFORM pg_temp.acepta('un ajuste de salida desde el saldo negativo',
        $$INSERT INTO app.inventory_movements (business_product_id, movement_type, quantity_delta, event_key)
          VALUES (9001, 'adjustment_out', -1, 'salida-negativa-9001')$$);
END $t$;

INSERT INTO resultado
SELECT 'el mostrador y el ajuste dejaron el saldo en -11', on_hand = -11, 'on_hand = ' || on_hand
FROM app.inventory_stocks WHERE business_product_id = 9001;

-- ADR-006: el fiado y lo confirmado por la pasarela se cobran con la venta abierta; el efectivo no.
INSERT INTO sales (id, business_id, buyer_id, channel, fulfillment_type)
VALUES (9005, 9001, 9001, 'app', 'pickup');
INSERT INTO sale_items (id, sale_id, business_id, business_product_id, product_id, product_name, quantity, unit_price)
VALUES (9005, 9005, 9001, 9001, 9001, 'Arroz 500 g', 1, 3000);
UPDATE sales SET subtotal = 3000 WHERE id = 9005;

DO $t$ BEGIN
    PERFORM pg_temp.rechaza('cobrar el efectivo antes de confirmar la venta',
        $$UPDATE app.payments SET status = 'succeeded', paid_at = now() WHERE id = 9001$$);
    PERFORM pg_temp.acepta('el fiado nace cobrado con la venta pendiente',
        $$INSERT INTO app.payments (id, sale_id, business_id, payment_method_id, amount, status, paid_at, idempotency_key)
          VALUES (9005, 9005, 9001, (SELECT id FROM app.payment_methods WHERE code = 'store_credit'), 3000, 'succeeded', now(), 'fiado-9005')$$);
    PERFORM pg_temp.rechaza('cancelar con lo cobrado sin devolución',
        $$UPDATE app.sales SET status = 'cancelled', cancelled_at = now() WHERE id = 9005$$);
    PERFORM pg_temp.acepta('apartar la devolución total',
        $$INSERT INTO app.payment_refunds (id, payment_id, amount, idempotency_key, reason) VALUES (9005, 9005, 3000, 'dev-9005', 'prueba')$$);
    PERFORM pg_temp.acepta('cancelar con la devolución en curso',
        $$UPDATE app.sales SET status = 'cancelled', cancelled_at = now() WHERE id = 9005$$);
    PERFORM pg_temp.rechaza('otra devolución sobre la venta ya cancelada',
        $$INSERT INTO app.payment_refunds (payment_id, amount, idempotency_key, reason) VALUES (9005, 1, 'dev-otra', 'prueba')$$);
    PERFORM pg_temp.acepta('confirmar la devolución en curso de la venta cancelada',
        $$UPDATE app.payment_refunds SET status = 'succeeded', confirmed_at = now() WHERE id = 9005$$);
END $t$;

-- ADR-007 §1: un despachado vuelve a «listo» solo devuelto a la tienda, con su evento, y otro lo toma.
INSERT INTO users (id, name, email) VALUES (9003, 'Domiciliario prueba', 'domi@example.test');
INSERT INTO couriers (id, user_id) VALUES (9001, 9003);
INSERT INTO business_couriers (business_id, courier_id) VALUES (9001, 9001);
INSERT INTO sales (id, business_id, buyer_id, channel, fulfillment_type)
VALUES (9006, 9001, 9001, 'app', 'delivery');
INSERT INTO sale_items (id, sale_id, business_id, business_product_id, product_id, product_name, quantity, unit_price)
VALUES (9006, 9006, 9001, 9001, 9001, 'Arroz 500 g', 1, 3000);
INSERT INTO sale_addresses (sale_id, address_line) VALUES (9006, 'Calle 1 # 2-3');
INSERT INTO sale_fulfillments (sale_id, business_id, type) VALUES (9006, 9001, 'delivery');
UPDATE sales SET subtotal = 3000, status = 'confirmed', confirmed_at = now() WHERE id = 9006;
UPDATE sale_fulfillments SET status = 'ready', ready_at = now() WHERE sale_id = 9006;
INSERT INTO delivery_assignments (id, sale_id, business_id, courier_id) VALUES (9001, 9006, 9001, 9001);
UPDATE sale_fulfillments SET status = 'dispatched', dispatched_at = now() WHERE sale_id = 9006;

DO $t$ BEGIN
    PERFORM pg_temp.rechaza('volver a «listo» con la asignación viva',
        $$UPDATE app.sale_fulfillments SET status = 'ready', dispatched_at = NULL WHERE sale_id = 9006$$);
    PERFORM pg_temp.acepta('cerrar la asignación devolviéndola a la tienda',
        $$UPDATE app.delivery_assignments SET ended_at = now(), end_reason = 'returned_to_store' WHERE id = 9001$$);
    PERFORM pg_temp.rechaza('volver a «listo» sin el evento de la devolución',
        $$UPDATE app.sale_fulfillments SET status = 'ready', dispatched_at = NULL WHERE sale_id = 9006$$);
    PERFORM pg_temp.acepta('el evento de la devolución, con su motivo',
        $$INSERT INTO app.delivery_events (delivery_assignment_id, event_type, notes) VALUES (9001, 'returned_to_store', 'prueba')$$);
    PERFORM pg_temp.rechaza('volver a «listo» sin borrar la hora del despacho',
        $$UPDATE app.sale_fulfillments SET status = 'ready' WHERE sale_id = 9006$$);
    PERFORM pg_temp.acepta('volver a «listo» devuelto a la tienda',
        $$UPDATE app.sale_fulfillments SET status = 'ready', dispatched_at = NULL WHERE sale_id = 9006$$);
    PERFORM pg_temp.acepta('otro viaje con una asignación nueva',
        $$INSERT INTO app.delivery_assignments (sale_id, business_id, courier_id) VALUES (9006, 9001, 9001)$$);
END $t$;

-- Conjuntos y comunicación (3.7): forma declarada, residencia y entradas con sus ventas
DO $t$ BEGIN
    PERFORM pg_temp.rechaza('un conjunto con cero torres declaradas',
        $$UPDATE app.residential_complexes SET towers_count = 0 WHERE id = 9001$$);
    PERFORM pg_temp.acepta('la forma declarada del conjunto',
        $$UPDATE app.residential_complexes SET towers_count = 3, apartments_per_tower = 12 WHERE id = 9001$$);
    PERFORM pg_temp.acepta('la residencia abierta de la vecina en su apartamento',
        $$INSERT INTO app.complex_unit_memberships (complex_unit_id, user_id, role)
          SELECT id, 9001, 'resident' FROM app.complex_units WHERE unit_code = '101' AND complex_id = 9001$$);
    PERFORM pg_temp.rechaza('otra residencia abierta en el mismo apartamento',
        $$INSERT INTO app.complex_unit_memberships (complex_unit_id, user_id, role)
          SELECT id, 9001, 'resident' FROM app.complex_units WHERE unit_code = '101' AND complex_id = 9001$$);
    PERFORM pg_temp.acepta('la residencia nueva nace por confirmar',
        $$SELECT 1 / (count(*) FILTER (WHERE confirmation_status = 'pending'))::int
          FROM app.complex_unit_memberships WHERE user_id = 9001 AND ended_at IS NULL$$);
    PERFORM pg_temp.rechaza('una residencia con un estado de confirmación inventado',
        $$UPDATE app.complex_unit_memberships SET confirmation_status = 'maybe' WHERE user_id = 9001$$);
    PERFORM pg_temp.acepta('el administrador confirma la residencia',
        $$UPDATE app.complex_unit_memberships SET confirmation_status = 'confirmed', reviewed_at = now()
          WHERE user_id = 9001 AND ended_at IS NULL$$);
    PERFORM pg_temp.acepta('la entrada del domiciliario unida a su venta',
        $$WITH e AS (INSERT INTO app.complex_entries (complex_id, kind, method, courier_id)
          VALUES (9001, 'courier', 'code', 9001) RETURNING id)
          INSERT INTO app.complex_entry_sales (complex_entry_id, sale_id) SELECT id, 9006 FROM e$$);
END $t$;

-- ADR-009 §5: el rol de la app no borra dinero, papeles ni historial; sí lo que el código borra.
SELECT format('SET LOCAL ROLE %I', :'runtime') \gexec
DO $t$ BEGIN
    PERFORM pg_temp.rechaza('la app borra un pago', $$DELETE FROM app.payments WHERE id = -1$$);
    PERFORM pg_temp.rechaza('la app borra una venta', $$DELETE FROM app.sales WHERE id = -1$$);
    PERFORM pg_temp.rechaza('la app borra una factura', $$DELETE FROM app.invoices WHERE id = -1$$);
    PERFORM pg_temp.rechaza('la app borra un giro', $$DELETE FROM app.payouts WHERE id = -1$$);
    PERFORM pg_temp.rechaza('la app borra una consignación', $$DELETE FROM app.cash_deposits WHERE id = -1$$);
    PERFORM pg_temp.rechaza('la app borra un movimiento del fiado', $$DELETE FROM app.store_credit_movements WHERE id = -1$$);
    PERFORM pg_temp.rechaza('la app borra una PQRS', $$DELETE FROM app.support_requests WHERE id = -1$$);
    PERFORM pg_temp.rechaza('la app borra una persona', $$DELETE FROM app.users WHERE id = -1$$);
    PERFORM pg_temp.acepta('la app poda avisos', $$DELETE FROM app.notifications WHERE id = -1$$);
    PERFORM pg_temp.acepta('la app quita un favorito', $$DELETE FROM app.business_user_favorites WHERE id = -1$$);
    PERFORM pg_temp.acepta('la app cierra sesiones', $$DELETE FROM app.sessions WHERE id = 'ninguna'$$);
END $t$;
RESET ROLE;

-- ADR-009 §5: el panel lee la auditoría por una vista sin valores sensibles; la tabla sigue cerrada.
INSERT INTO audit.audits (event, auditable_type, auditable_id, old_values, new_values) VALUES
    ('updated', 'App\Models\User', 9001, '{"name": "Vecina", "password": "x", "delivery_pin": "1234"}',
     '{"name": "Vecina", "perfil": {"remember_token": "t", "pin_hash": "h", "two_factor_secret": "s"}}');
SELECT format('SET LOCAL ROLE %I', :'runtime') \gexec
DO $t$ BEGIN
    PERFORM pg_temp.acepta('la app lee la auditoría por la vista del panel',
        $$SELECT count(*) FROM audit.audits_panel$$);
    PERFORM pg_temp.rechaza('la app lee los valores crudos de la auditoría',
        $$SELECT old_values FROM audit.audits$$);
    PERFORM pg_temp.rechaza('la app cambia auditoría', $$UPDATE audit.audits SET event = event$$);
    PERFORM pg_temp.rechaza('la app vacía la auditoría', $$TRUNCATE audit.audits$$);
    PERFORM pg_temp.rechaza('la app escribe en la vista del panel',
        $$INSERT INTO audit.audits_panel (event, auditable_type, auditable_id) VALUES ('created', 'x', 1)$$);
    PERFORM pg_temp.rechaza('la app cambia la auditoría por la vista', $$UPDATE audit.audits_panel SET event = event$$);
    PERFORM pg_temp.rechaza('la app borra la auditoría por la vista', $$DELETE FROM audit.audits_panel$$);
END $t$;
INSERT INTO resultado
SELECT 'la vista del panel no muestra claves, tokens, secretos ni PIN',
       count(*) = 1 AND bool_and(v.texto !~ '(password|token|secret|pin)' AND v.texto ~ 'Vecina'),
       string_agg(v.texto, ' ')
FROM audit.audits_panel p, LATERAL (SELECT concat(p.old_values::text, ' ', p.new_values::text) AS texto) v
WHERE p.auditable_type = 'App\Models\User' AND p.auditable_id = 9001;
RESET ROLE;

-- ADR-009 hecho 12: la auditoría se conserva dos años y solo se poda con audit.prune_audits.
INSERT INTO audit.audits (event, auditable_type, auditable_id, created_at, updated_at) VALUES
    ('updated', 'Poda\Vieja', 9101, now() - interval '25 months', now() - interval '25 months'),
    ('updated', 'Poda\Reciente', 9102, now() - interval '23 months', now() - interval '23 months');
DO $t$ BEGIN
    PERFORM set_config('vecipaya.poda_auditoria', 'on', true);
    PERFORM pg_temp.rechaza('ni con la marca de poda se borra auditoría de menos de dos años',
        $$DELETE FROM audit.audits WHERE auditable_type = 'Poda\Reciente'$$);
    PERFORM pg_temp.rechaza('ni con la marca de poda se cambia la auditoría',
        $$UPDATE audit.audits SET event = event WHERE auditable_type = 'Poda\Vieja'$$);
    PERFORM set_config('vecipaya.poda_auditoria', 'off', true);
END $t$;
SELECT format('SET LOCAL ROLE %I', :'runtime') \gexec
DO $t$ BEGIN
    PERFORM set_config('vecipaya.poda_auditoria', 'on', true);
    PERFORM pg_temp.rechaza('la app borra auditoría vieja sin pasar por la función',
        $$DELETE FROM audit.audits WHERE auditable_type = 'Poda\Vieja'$$);
    PERFORM set_config('vecipaya.poda_auditoria', 'off', true);
    PERFORM pg_temp.rechaza('la poda no acepta tandas fuera de rango', $$SELECT audit.prune_audits(0)$$);
    PERFORM pg_temp.acepta('la app poda la auditoría con audit.prune_audits', $$SELECT audit.prune_audits(1000)$$);
END $t$;
RESET ROLE;
INSERT INTO resultado
SELECT 'la poda borra lo de más de dos años y deja lo reciente',
       NOT EXISTS (SELECT 1 FROM audit.audits WHERE auditable_type = 'Poda\Vieja')
       AND EXISTS (SELECT 1 FROM audit.audits WHERE auditable_type = 'Poda\Reciente'),
       'vieja borrada, reciente intacta';

-- ADR-006 hecho 12: el borrador que espera a Bold aparta el cupón; si el cobro falla, lo suelta.
INSERT INTO coupons (id, code, value, max_uses, starts_at, ends_at)
VALUES (9001, 'INTEGRIDAD', 10, 1, CURRENT_DATE - 1, CURRENT_DATE + 1);
INSERT INTO sales (id, business_id, buyer_id, channel, fulfillment_type) VALUES
    (9010, 9001, 9001, 'app', 'pickup'),
    (9011, 9001, 9001, 'app', 'pickup');
INSERT INTO payments (id, sale_id, business_id, payment_method_id, amount, idempotency_key)
VALUES (9010, 9010, 9001, (SELECT id FROM payment_methods WHERE code = 'cash'), 3000, 'cupon-9010');
INSERT INTO sale_discounts (sale_id, business_id, coupon_id, type, amount, funding_source)
VALUES (9010, 9001, 9001, 'coupon', 300, 'platform');

DO $t$ BEGIN
    PERFORM pg_temp.rechaza('el cupón apartado por un borrador que espera el cobro',
        $$INSERT INTO app.sale_discounts (sale_id, business_id, coupon_id, type, amount, funding_source)
          VALUES (9011, 9001, 9001, 'coupon', 300, 'platform')$$);
    UPDATE app.payments SET status = 'failed' WHERE id = 9010;
    PERFORM pg_temp.acepta('el cupón del borrador con el cobro fallido vuelve',
        $$INSERT INTO app.sale_discounts (sale_id, business_id, coupon_id, type, amount, funding_source)
          VALUES (9011, 9001, 9001, 'coupon', 300, 'platform')$$);
END $t$;

INSERT INTO payments (id, sale_id, business_id, payment_method_id, amount, idempotency_key)
VALUES (9011, 9011, 9001, (SELECT id FROM payment_methods WHERE code = 'cash'), 3000, 'cupon-9011');
INSERT INTO resultado
SELECT 'v_coupon_usage no cuenta el cobro fallido', reserved_or_used = 1, 'usos = ' || reserved_or_used
FROM app.v_coupon_usage WHERE coupon_id = 9001;

-- El cobro que nadie pagó en una hora deja de apartar: la fecha se corre a mano, sin el trigger del pago.
ALTER TABLE payments DISABLE TRIGGER trg_payments_lifecycle;
UPDATE payments SET created_at = now() - interval '61 minutes' WHERE id = 9011;
ALTER TABLE payments ENABLE TRIGGER trg_payments_lifecycle;
INSERT INTO resultado
SELECT 'v_coupon_usage no cuenta el borrador que esperó más de una hora', reserved_or_used = 0, 'usos = ' || reserved_or_used
FROM app.v_coupon_usage WHERE coupon_id = 9001;
INSERT INTO sales (id, business_id, buyer_id, channel, fulfillment_type)
VALUES (9012, 9001, 9001, 'app', 'pickup');

DO $t$ BEGIN
    PERFORM pg_temp.acepta('el cupón del borrador que esperó más de una hora vuelve',
        $$INSERT INTO app.sale_discounts (sale_id, business_id, coupon_id, type, amount, funding_source)
          VALUES (9012, 9001, 9001, 'coupon', 300, 'platform')$$);
END $t$;

-- Anular el corte del que partió otro vivo cobraría su rojo dos veces: primero se anula el más nuevo.
INSERT INTO settlements (id, type, business_id, period_start, period_end, net_payable, carried_in) VALUES
    (9001, 'business', 9001, CURRENT_DATE - 1, CURRENT_DATE - 1, -5000, -5000);
INSERT INTO settlements (id, type, business_id, period_start, period_end, carried_from_id, net_payable, carried_in) VALUES
    (9002, 'business', 9001, CURRENT_DATE, CURRENT_DATE, 9001, -5000, -5000);

DO $t$ BEGIN
    PERFORM pg_temp.rechaza('anular el corte que otro vivo arrastró',
        $$UPDATE app.settlements SET status = 'cancelled' WHERE id = 9001$$);
    UPDATE app.settlements SET status = 'cancelled' WHERE id = 9002;
    PERFORM pg_temp.acepta('anular el corte cuando ya no lo arrastra ninguno vivo',
        $$UPDATE app.settlements SET status = 'cancelled' WHERE id = 9001$$);
END $t$;

-- Resumen: una fila por caso; si alguno falló, se detiene con error.
SELECT CASE WHEN ok THEN 'PASA' ELSE 'FALLA' END AS estado, caso, detalle FROM resultado;

DO $t$
DECLARE fallas int;
BEGIN
    SELECT count(*) INTO fallas FROM resultado WHERE NOT ok;
    IF fallas > 0 THEN
        RAISE EXCEPTION 'integridad: % caso(s) fallaron', fallas;
    END IF;
END $t$;

-- Por stdout y no con NOTICE: PowerShell 5.1 toma cualquier línea de stderr como un error.
SELECT format('integridad: %s casos, todos pasan', count(*)) AS resumen FROM resultado;

ROLLBACK;
