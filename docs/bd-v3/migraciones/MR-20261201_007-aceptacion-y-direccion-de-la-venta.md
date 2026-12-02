# Migration Review — 2026_12_01_000009 (aceptación y dirección de la venta)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** PR «feat: pedidos y ventas sobre la V3» (módulo 3.4, rama `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** additive (dos columnas nulas, un CHECK, una FK y un índice)
- **Status:** applied (local) — **aprobada por el dueño el 2026-12-02** (hechos 1 y 2 de
  [ADR-005](../adr/ADR-005-pedidos-y-ventas.md), «Hechos que salieron»)

## Scope and DDL

```sql
ALTER TABLE app.sales ADD COLUMN accepted_at timestamptz;
ALTER TABLE app.sales ADD CONSTRAINT ck_sales_accepted_at
    CHECK (accepted_at IS NULL OR accepted_at >= created_at);
ALTER TABLE app.sale_addresses ADD COLUMN user_address_id bigint;
ALTER TABLE app.sale_addresses ADD CONSTRAINT fk_sale_addresses_user_address_id
    FOREIGN KEY (user_address_id) REFERENCES app.user_addresses(id) ON DELETE RESTRICT;
CREATE INDEX idx_sale_addresses_user_address_id ON app.sale_addresses (user_address_id);
```

1. **`sales.accepted_at`.** VERIFIED (`guard_sale_child`): las líneas solo cambian con la venta en
   `draft` o `pending`. Un pedido con algo por pesar se acepta (estado 2) y se pesa después; si aceptar
   lo confirmara, el pesaje ya no podría ajustar la línea (ADR-005 §5). Con esta marca la venta sigue
   `pending` hasta pesar y la app la ve en preparación: estado 2 = `confirmed`, o `pending` con
   `accepted_at`. Lo que no lleva pesaje se confirma al aceptar, como dice la tabla del ADR.
2. **`sale_addresses.user_address_id`.** La copia de la dirección no decía de qué dirección guardada
   salió, y la API publica `delivery_address.address_id` (forma congelada de `POST /v1/orders/orders`).
   `RESTRICT` y no `SET NULL`: la copia de una venta confirmada no se edita (`guard_sale_child`), así que
   un `SET NULL` rompería el borrado; la app retira direcciones con `status = 0`, no las borra.

## Compatibility and data

- **Existing code compatibility:** `Ventas\CicloDeLaVenta::aceptar` escribe `accepted_at`;
  `OrdersSales::ESTADO_SQL` y el accesor `state` lo leen. `ArmadoDelPedido` guarda `user_address_id`;
  `OrdersSales::address()` llega por ahí a la dirección guardada.
- **Data migration/backfill:** no hay; base nueva. Al volcar MySQL: `accepted_at` = fecha del primer
  `status_history` en 2 (o nula), `user_address_id` = `orderssales.address_id`.
- **Constraints/tenant isolation:** sin cambio; la venta sigue atada a su `business_id`.
- **Privilegios:** heredan los de la tabla (`vecipaya_app=arwd`, VERIFIED con `\dp`).
- **API impacts:** ninguno; mantiene `state` y `delivery_address.address_id` como hoy.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `ADD COLUMN` nula sin default: solo catálogo; el CHECK y la FK recorren tablas vacías | — |
| Long-running operation | < 0,1 s (VERIFIED local) | — |
| Index growth | Un índice sobre `user_address_id` (para la FK) | — |
| Replication/WAL | No aplica | — |

## Verification

- [x] Applied from empty database (`scripts/v3-local.ps1`; `integridad.sql` 28/28 después)
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva)
- [x] `down()` probado en `vecipaya_v3_test` y aplicada otra vez
- [x] Pruebas `tests/V3/Ventas`: aceptar con pesaje pendiente deja `pending` y estado 2; pesar confirma;
      el pedido publica `delivery_address.address_id`
- [ ] Key queries checked if affected — pendiente de volumen (NEEDS_EVIDENCE)
- [x] Roll-forward/rollback plan documented (`down()` quita índice, FK, CHECK y columnas)

## Deployment & recovery

1. Preflight: base V3 aprovisionada (`scripts/v3-local.ps1`).
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.sales` (`accepted_at`, `ck_sales_accepted_at`) y `\d app.sale_addresses`.
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, al aprobar el PR.
