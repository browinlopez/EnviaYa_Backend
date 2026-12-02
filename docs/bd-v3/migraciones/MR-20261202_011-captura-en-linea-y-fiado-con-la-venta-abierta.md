# Migration Review — 2026_12_02_000013 (captura en línea y fiado con la venta abierta)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** módulo 3.5 «pagos» (rama `feature/v3-pagos` → `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** función de trigger reemplazada (afloja una regla de captura)
- **Status:** applied (local) — **aprobada por el dueño el 2026-12-02** (hecho 1 de
  [ADR-006](../adr/ADR-006-pagos.md#hechos-que-salieron-al-implementarlo-aprobados-por-el-dueño-el-2026-12-02))

## Scope and DDL

ADR-006 (aprobado) dice que el fiado queda `succeeded` **al crear el pedido** (§4) y que el pago con
Bold queda `succeeded` **cuando Bold lo confirma** (§2). VERIFIED: `guard_payment` solo deja capturar
con la venta en `confirmed` («Confirm final sale price before payment capture»), y la venta de la app
nace `pending` (o `draft` mientras espera a Bold) y se confirma al aceptar o al terminar de pesar
(ADR-005). Sin este cambio las dos decisiones del ADR son imposibles.

```sql
CREATE OR REPLACE FUNCTION app.guard_payment() … -- la de schema_full.sql con una condición más
```

La captura (`status = 'succeeded'`) se admite con la venta en `draft` o `pending` **solo si**:

- el medio es `store_credit` (el fiado), o
- el pago trae `payment_transaction_id`, es decir, la pasarela ya confirmó la transacción (y el resto
  del trigger exige que esa transacción esté `succeeded` y por el mismo monto).

Todo lo demás sigue igual: el efectivo y la transferencia del mostrador solo se capturan con la venta
`confirmed`; no se captura más que el total pendiente; `cash_tendered` solo en efectivo; el proveedor
del pago coincide con el del intento; un pago terminal no se edita.

## Compatibility and data

- **Existing code compatibility:** `CreditoDeTienda::cobrar` crea el pago `succeeded` y el cargo del
  fiado dentro de la transacción del pedido; `ConfirmacionDePago` captura el pago de Bold al confirmar la
  consulta. El pesaje no cambia el total (hecho 3 de ADR-005), así que lo capturado sigue cuadrando.
- **Data migration/backfill:** no hay.
- **API impacts:** ninguno de forma; vuelve el comportamiento de hoy (el pago en línea y el fiado cuentan
  como pagados desde que se pagan).

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `CREATE OR REPLACE FUNCTION` es de catálogo | — |
| Long-running operation | < 0,1 s (VERIFIED local) | — |
| Capturar algo que luego cambie de precio | el pesaje conserva `line_total` (ADR-005, hecho 3) | si los centavos se mueven, completar la venta falla con «Sale not fully paid» y se ve |

## Verification

- [x] Applied from empty database (`scripts/v3-local.ps1`); `integridad.sql` 40/40: el efectivo no se cobra
      con la venta pendiente, el fiado sí.
- [x] `down()` probado en `vecipaya_v3_test` (vuelve la función de `schema_full.sql`) y aplicada otra vez.
- [x] Pruebas `tests/V3/Pagos/FiadoTest` y `tests/V3/Pagos/PasarelaBoldTest`.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\sf app.guard_payment` (condición con `store_credit`).
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, 2026-12-02.
