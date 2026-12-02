# Migration Review — 2026_12_02_000011 (motivo y autor de la cancelación)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** PR #37 «feat: pedidos y ventas sobre la V3» (módulo 3.4, rama `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** additive (dos columnas nulas, FK, dos CHECK, un índice)
- **Status:** applied (local) — **aprobada por el dueño el 2026-12-02** (hecho 10 de
  [ADR-005](../adr/ADR-005-pedidos-y-ventas.md))

## Scope and DDL

Hoy `status_history` guarda el motivo y quién canceló. En la V3 `sale_status_history` lo escribe el
trigger sin motivo ni autor, y el runtime no puede escribirlo; la venta cancelada los guarda ella.

```sql
ALTER TABLE app.sales ADD COLUMN cancellation_reason text;
ALTER TABLE app.sales ADD COLUMN cancelled_by bigint;
ALTER TABLE app.sales ADD CONSTRAINT fk_sales_cancelled_by
    FOREIGN KEY (cancelled_by) REFERENCES app.users(id) ON DELETE RESTRICT;
ALTER TABLE app.sales ADD CONSTRAINT ck_sales_cancellation
    CHECK ((cancellation_reason IS NULL AND cancelled_by IS NULL) OR cancelled_at IS NOT NULL);
ALTER TABLE app.sales ADD CONSTRAINT ck_sales_cancellation_reason_length
    CHECK (cancellation_reason IS NULL OR length(cancellation_reason) BETWEEN 1 AND 500);
CREATE INDEX idx_sales_cancelled_by ON app.sales (cancelled_by);
```

- `RESTRICT` y no `SET NULL`: una venta cancelada es terminal y `guard_sale` no deja editarla, así que
  un `SET NULL` rompería el borrado del usuario; igual que `created_by`.
- Motivo y autor solo existen en una venta cancelada; 500 caracteres es el tope que ya pide
  `CancelarPedidoRequest`.
- `guard_sale` no los lista entre lo inmutable de una venta confirmada; se escriben en el mismo
  `UPDATE` que la pasa a `cancelled`.

## Compatibility and data

- **Existing code compatibility:** `CicloDeLaVenta::cancelar` los escribe; los tres caminos (comprador,
  tienda y devolución de una entrega fallida) pasan por `CancelacionDelPedido`. La API sigue
  respondiendo `motivo` igual que hoy.
- **Data migration/backfill:** no hay; al volcar MySQL salen de `status_history` (`status_history = 5`).
- **Privilegios:** heredan los de `sales`.
- **API impacts:** ninguno.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `ADD COLUMN` nula sin default; CHECK y FK recorren una tabla vacía | — |
| Long-running operation | < 0,1 s (VERIFIED local) | — |
| Index growth | Un índice para la FK | — |

## Verification

- [x] Applied from empty database (`scripts/v3-local.ps1`; `integridad.sql` 32/32)
- [x] `down()` probado en `vecipaya_v3_test` y aplicada otra vez
- [x] Pruebas `tests/V3/Ventas`: el comprador, la tienda y la devolución dejan motivo y autor; un motivo
      en una venta sin cancelar se rechaza
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva)

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.sales` (las dos columnas, `ck_sales_cancellation`, `fk_sales_cancelled_by`).
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, 2026-12-02.
