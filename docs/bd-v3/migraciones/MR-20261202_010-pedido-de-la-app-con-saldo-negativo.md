# Migration Review — 2026_12_02_000012 (pedido de la app con saldo negativo)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** PR #37 «feat: pedidos y ventas sobre la V3» (módulo 3.4, rama `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** función de trigger reemplazada (amplía la excepción al estándar)
- **Status:** applied (local) — **aprobada por el dueño el 2026-12-02** («Standard exception» de
  [ADR-005](../adr/ADR-005-pedidos-y-ventas.md))

## Scope and DDL

Hoy en MySQL un pedido del vecino nunca se frena por saldo: `ExistenciasDelPedido` resta sin mirar y
el saldo puede quedar negativo (lo dice su propio comentario). El dueño pidió lo mismo en la V3: «como
hoy: la app también puede quedar en negativo».

```sql
CREATE OR REPLACE FUNCTION app.apply_inventory_reservation() … -- la de schema_full.sql con `libre`
```

`libre := channel IN ('app', 'chat')` de la venta. Solo cuando es `libre`, la reserva no exige
`on_hand - reserved >= quantity` ni saldo en el lote. Lo demás queda igual: la reserva no pasa de la
cantidad de su línea, vence (`expires_at`), no se aparta de un lote vencido, su oferta cuadra con la
línea, y la transición `active` → `released`/`consumed`/`expired` es la misma.

- Lo apartado (`reserved`) puede pasar de lo físico (`on_hand`); al entregar, el consumo de la reserva
  ya podía bajar `on_hand` de cero desde la migración 000010.
- `ck_inventory_stocks_balance` sigue en `reserved >= 0` (000010); no cambia.
- **Sigue rechazado:** un ajuste o una salida que no sea venta (y sin reserva) que deje el saldo bajo
  cero o bajo lo apartado; apartar más que la línea.

## Compatibility and data

- **Existing code compatibility:** `InventarioV3::reservar` crea la fila de saldo si la oferta no tenía
  y aparta sin el lote si está vencido (el pedido no se frena). `OrderController` y el pesaje ya no
  responden 422 `sin_existencias`. La API no cambia de forma: `amount`/`stock_weight` y
  `v_inventory_availability` dan el número vendible, negativo si se apartó de más; «tengo N» lo pone en N.
- **Data migration/backfill:** no hay.
- **API impacts:** vuelve el comportamiento de hoy (el pedido no se rechaza por saldo).

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `CREATE OR REPLACE FUNCTION` es de catálogo | — |
| Long-running operation | < 0,1 s (VERIFIED local) | — |
| Vender lo que no hay | lo mismo que hoy | el negativo es la señal para el dueño |

## Verification

- [x] Applied from empty database (`scripts/v3-local.ps1`; `integridad.sql` 33/33: la app aparta de más,
      apartar más que la línea se rechaza, un ajuste de salida desde negativo se rechaza)
- [x] `down()` probado en `vecipaya_v3_test` (vuelve la función de `schema_full.sql`) y aplicada otra vez
- [x] Pruebas `tests/V3/Ventas/CancelacionYExistenciasTest` (dos vecinos piden la última unidad, los dos
      pasan, cancelar suelta, entregados dejan −1, «tengo 4» deja 4) y `tests/V3/Catalogo/InventarioTest`
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva)

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\sf app.apply_inventory_reservation` (variable `libre`).
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, 2026-12-02.
