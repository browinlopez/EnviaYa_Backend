# Migration Review — 2026_12_05_000027 (cobro sin pedido y cuadre con Bold)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** auditoría de la plata, aprobada por el dueño el 2026-12-05
  ([ADR-006](../adr/ADR-006-pagos.md) hecho 17, [ADR-009](../adr/ADR-009-finanzas-y-caja.md) hecho 42) —
  rama `feature/v3-cobros-sin-pedido-cuadre` → `v3/postgres`
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** tabla nueva, columnas nulas con sus checks y un único nuevo, sin tocar datos
- **Status:** applied (local) — aprobado por el dueño (2026-12-05)

## Scope and DDL

VERIFIED: el cobro que Bold aprobó sobre un pago ya cerrado (ADR-006 hecho 15) solo quedaba marcado en
`payment_events`; no había dónde guardar cómo se resolvió. `payment_refunds` no sirve: `guard_payment_refund`
exige un pago `succeeded`, y ese pago quedó `failed`. VERIFIED: `reconciliations` y `reconciliation_items`
existían sin uso (ADR-009 hecho 39) y no tenían la clase de la diferencia ni quién la revisó.

```sql
CREATE TABLE app.unmatched_capture_resolutions (
    id, payment_intent_id UNIQUE → payment_intents, payment_event_id → payment_events,
    action IN ('refund','assign','dismiss'), amount > 0, provider_transaction_id,
    refund_status IN ('voided','requested') solo con refund, provider_refund_id,
    assigned_payment_id → payments solo con assign, note (≥ 5 letras al descartar),
    resolved_by → users NOT NULL, resolved_at NOT NULL DEFAULT now());
-- inmutable: trg_unmatched_capture_resolutions_immutable (app.prevent_mutation)
ALTER TABLE app.reconciliations ADD CONSTRAINT uq_reconciliations_provider_period UNIQUE (provider, period_start, period_end);
ALTER TABLE app.reconciliation_items
    ADD COLUMN kind text,          -- matched | missing_in_provider | missing_in_ours | amount_mismatch | provider_error
    ADD COLUMN resolved_by bigint, -- → users
    ADD COLUMN resolved_at timestamptz,
    ADD COLUMN resolution_note text, -- obligatoria (≥ 5) cuando hay resolved_at
    ADD CONSTRAINT ck_reconciliation_items_kind ..., ck_reconciliation_items_resolution ..., fk_reconciliation_items_resolved_by ...;
```

Alternativa descartada: columnas de resolución en `payments` (como en Devs). `guard_payment` deja inmutable
un pago cerrado y la resolución es un hecho aparte, con su autor.

## Compatibility and data

- **Existing code compatibility:** `GET /v1/admin/payments` agrega campos opcionales (`captura_*`,
  `methods_id`) y el filtro `sin_capturar_resueltos`; `sin_capturar` ya no trae lo resuelto.
- **Data migration/backfill:** ninguno (no hay producción en la V3; MySQL no tiene estas tablas).
- **Permisos:** el rol de la app recibe `SELECT, INSERT, UPDATE` por los privilegios por defecto del
  esquema y no `DELETE` (migración 000018); el trigger impide además cambiar o borrar una resolución.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `ALTER TABLE` con columnas nulas sin default y un único sobre tablas vacías | sin reescritura |
| Único del cuadre | `reconciliations` no tenía filas (ADR-009 hecho 39) | no puede chocar |

## Verification

- [x] Aplicada en la base de pruebas; `migrate:rollback --step=1` y aplicada otra vez.
- [x] `tests/V3/Pagos/CobrosSinPedidoTest.php` y `CuadreConBoldTest.php` (nuevas); suite V3 completa.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d+ app.unmatched_capture_resolutions` y `\d+ app.reconciliation_items`.
4. Failure response: `migrate:rollback` de la migración (borra la tabla nueva y las columnas).

**Human approval:** dueño del producto, 2026-12-05.
