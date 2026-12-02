# Migration Review — 2026_12_02_000014 (cancelar con la devolución en curso)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** módulo 3.5 «pagos» (rama `feature/v3-pagos` → `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** dos funciones de trigger reemplazadas (afloja el orden devolución → cancelación)
- **Status:** applied (local) — **aprobada por el dueño el 2026-12-02** (hecho 2 de
  [ADR-006](../adr/ADR-006-pagos.md#hechos-que-salieron-al-implementarlo-aprobados-por-el-dueño-el-2026-12-02))

## Scope and DDL

ADR-006 §3: «devoluciones como hoy». VERIFIED en MySQL: cancelar nunca espera a la pasarela; la
devolución se pide después y puede quedar `solicitada` (Bold la aprueba días después), `manual` (QR y
PSE, que Bold no devuelve solo) o `pendiente` (Bold no contestó). VERIFIED en la V3: `guard_sale` no
deja cancelar mientras lo cobrado menos lo devuelto **con éxito** no sea cero, y `guard_payment_refund`
no deja tocar ninguna devolución de una venta cancelada. Juntos obligaban a esperar a Bold para cancelar
o a no poder confirmar nunca una devolución en curso.

```sql
CREATE OR REPLACE FUNCTION app.guard_sale() …           -- al cancelar, la devolución `pending` también cuenta
CREATE OR REPLACE FUNCTION app.guard_payment_refund() … -- en una venta cancelada se confirma o rechaza la que había
```

- `guard_sale`, rama de cancelación: `net_paid` = cobrado − devuelto (`succeeded`) − **en curso
  (`pending`)**. El resto de la rama no cambia (reverso del fiado para las devoluciones hechas, kardex
  devuelto, entrega cerrada).
- `guard_payment_refund`: con la venta `cancelled` sigue rechazando una devolución **nueva** (`INSERT`),
  pero deja pasar la `UPDATE` de una en curso a `succeeded`/`failed` (el resto del trigger sigue: solo
  desde `pending`, solo `status`, `provider_refund_id` y `confirmed_at`, y sin pasarse del pago).

## Compatibility and data

- **Existing code compatibility:** `CancelacionDelPedido` aparta la devolución total (`pending`) de cada
  pago de Bold y el reverso del fiado (`succeeded` + `reversal`) antes de cancelar; después del commit
  `DevolucionDelPedido` anula (`succeeded`, `void:<transacción>`) o pide el reembolso (`pending` con el id
  de Bold). Un aviso `VOID_APPROVED` confirmado por la consulta la cierra.
- **Data migration/backfill:** no hay.
- **API impacts:** ninguno; `devolucion` / `refund_status` siguen con `anulada`, `solicitada`, `devuelta`,
  `manual`, `pendiente`.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `CREATE OR REPLACE FUNCTION` es de catálogo | — |
| Una devolución en curso que Bold rechaza | la venta queda cancelada con plata sin devolver | queda `failed` y visible; reintentarla es de finanzas (3.8) |

## Verification

- [x] Applied from empty database; `integridad.sql` 40/40 (cancelar sin devolución se rechaza, con la
      devolución en curso pasa, otra devolución sobre la cancelada se rechaza, confirmar la en curso pasa).
- [x] `down()` probado en `vecipaya_v3_test` y aplicada otra vez.
- [x] Pruebas `tests/V3/Pagos/EfectivoYDevolucionesTest` y `tests/V3/Pagos/FiadoTest`.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\sf app.guard_sale` y `\sf app.guard_payment_refund`.
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, 2026-12-02.
