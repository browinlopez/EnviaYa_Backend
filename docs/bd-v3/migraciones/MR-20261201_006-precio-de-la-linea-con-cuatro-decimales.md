# Migration Review — 2026_12_01_000008 (precio de la línea con cuatro decimales)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** PR «feat: pedidos y ventas sobre la V3» (módulo 3.4, rama `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** type widening (`numeric(16,2)` → `numeric(16,4)`), con columna generada recreada
- **Status:** applied (local) — decisión 6 de [ADR-005](../adr/ADR-005-pedidos-y-ventas.md) (aprobada)

## Scope and DDL

La línea de una venta copia el precio de la oferta por la unidad del kardex (ADR-004: la libra va por
gramo). Con 2 decimales el precio por gramo se redondea al copiarlo y la línea ya no cuadra con lo
que vio el comprador; con 4 vuelve exacto, igual que `business_products.price` (MR-20261201_005).

```sql
ALTER TABLE app.sale_items DROP COLUMN line_total;
ALTER TABLE app.sale_items ALTER COLUMN unit_price TYPE numeric(16,4);
ALTER TABLE app.sale_items ADD COLUMN line_total numeric(16,2)
    GENERATED ALWAYS AS (round(quantity * unit_price, 2)) STORED;
ALTER TABLE app.sale_items ADD CONSTRAINT ck_sale_items_line_total_finite
    CHECK (line_total <> 'NaN'::numeric);
```

- VERIFIED con `pg_depend`: ninguna vista lee `sale_items.unit_price` ni `line_total`. Lo que impide
  cambiar el tipo es la columna generada `line_total`: se suelta y se crea igual, con su CHECK.
- `guard_sale` (plpgsql) lee `line_total` por nombre al confirmar; no depende de su posición.
- Los triggers de `sale_items` (`trg_sale_items_editable`, `trg_sale_items_reserved`) son por fila y no
  por columna: no impiden el `ALTER`.
- `line_total` sigue en `numeric(16,2)`: lo cobrado se redondea a centavos.

## Compatibility and data

- **Existing code compatibility:** `ArmadoDelPedido`, la venta de mostrador y el pesaje escriben el
  precio con 4 decimales (`Support\PrecioDeLaLinea`); `OrdersSalesDetail` lo publica por la unidad de la
  app con 2, como antes.
- **Data migration/backfill:** no hay; la base V3 no tiene ventas. Al volcar MySQL, el precio de las
  líneas por libra se divide entre 500.
- **Privilegios:** sin cambio (`vecipaya_app=arwd`, VERIFIED con `\dp`).
- **API impacts:** ninguno.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `ALTER TYPE` y la columna generada reescriben `sale_items` con `ACCESS EXCLUSIVE` | base nueva y vacía; en producción, ventana de mantenimiento |
| Long-running operation | < 0,8 s (VERIFIED local) | — |
| Index growth | Ninguno sobre `unit_price` ni `line_total` | — |
| Replication/WAL | No aplica | — |

## Verification

- [x] Applied from empty database (`scripts/v3-local.ps1`; `integridad.sql` 28/28 después)
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva)
- [x] `down()` probado en `vecipaya_v3_test` (vuelve a 16,2) y aplicada otra vez
- [x] Pruebas `tests/V3/Ventas`: la libra a $9.000 se cobra $13.500 por 750 g y el pesaje deja lo cobrado
- [ ] Key queries checked if affected — pendiente de volumen (NEEDS_EVIDENCE)
- [x] Roll-forward/rollback plan documented (`down()` vuelve a `numeric(16,2)`; redondea lo de 4 decimales)

## Deployment & recovery

1. Preflight: base V3 aprovisionada (`scripts/v3-local.ps1`).
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.sale_items` (`unit_price numeric(16,4)`, `line_total` generada, su CHECK).
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, al aprobar el PR.
