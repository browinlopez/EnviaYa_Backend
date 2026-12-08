# Migration Review — 2026_12_02_000010 (mostrador con saldo negativo)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** PR #37 «feat: pedidos y ventas sobre la V3» (módulo 3.4, rama `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** constraint relaxation + función de trigger reemplazada (excepción al estándar)
- **Status:** applied (local) — **aprobada por el dueño el 2026-12-02** («Standard exception» de
  [ADR-005](../adr/ADR-005-pedidos-y-ventas.md))

## Scope and DDL

El dueño pidió que el mostrador venda aunque el saldo registrado no alcance: no todas las tiendas
actualizan su inventario, y la venta ya pasó en el mostrador. Hoy en MySQL el saldo también puede
quedar negativo.

```sql
ALTER TABLE app.inventory_stocks DROP CONSTRAINT ck_inventory_stocks_balance;
ALTER TABLE app.inventory_stocks ADD CONSTRAINT ck_inventory_stocks_balance CHECK (reserved >= 0);
CREATE OR REPLACE FUNCTION app.apply_inventory_movement() … -- la de schema_full.sql con `libre`
```

En `apply_inventory_movement` se calcula
`libre := (movimiento 'sale' sin reserva de una venta 'pos') OR reservation_id IS NOT NULL OR quantity_delta >= 0`
y, solo cuando es `libre`, no se exige `on_hand + delta >= reserved` ni el saldo del lote. Todo lo demás
de la función queda igual (venta confirmada, línea, reserva que cuadra, lote vencido, idempotencia).

- **Por qué también la reserva y las entradas:** si el mostrador vende unidades que un pedido de la
  app ya había apartado, ese pedido tiene que poder entregarse; y una entrada (compra, «tengo N») tiene
  que poder subir un saldo negativo. Las dos solo se saltan el control cuando el saldo ya quedó por
  debajo, y eso solo lo puede causar el mostrador.
- **Lo que sigue rechazado:** apartar para la app o el chat más de lo vendible
  (`apply_inventory_reservation` no cambia), un ajuste de salida que deje el saldo bajo cero o bajo lo
  apartado, `reserved < 0`.
- El dueño de la función sigue siendo `vecipaya_migrador`; conserva `SECURITY DEFINER` y su
  `search_path`.

## Compatibility and data

- **Existing code compatibility:** `InventarioV3::venderEnMostrador` descuenta la línea del mostrador sin
  apartar y crea la fila de saldo si no existía; `VentaDeMostradorController` ya no responde 422 por
  saldo. La API (`amount`, `stock_weight`) y `v_inventory_availability` muestran el negativo tal cual;
  `InventarioV3::ajustarA` («tengo N») lo pone al día con un `adjustment_in`.
- **Data migration/backfill:** no hay.
- **Privilegios:** sin cambio; el runtime sigue sin escribir `inventory_stocks`.
- **API impacts:** ninguno en la forma; el mostrador ya no rechaza por saldo.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `ADD CONSTRAINT` recorre `inventory_stocks`; `CREATE OR REPLACE FUNCTION` es de catálogo | base nueva |
| Long-running operation | < 0,3 s (VERIFIED local) | — |
| Saldo negativo mal leído | el negativo se publica tal cual | es la señal pedida por el dueño |

## Verification

- [x] Applied from empty database (`scripts/v3-local.ps1`; `integridad.sql` 32/32: la app no aparta de
      más, el mostrador deja el saldo en −4, un ajuste de salida desde negativo se rechaza)
- [x] `down()` probado en `vecipaya_v3_test` (vuelve la función y el CHECK de `schema_full.sql`) y aplicada otra vez
- [x] Pruebas `tests/V3/Ventas/MostradorTest` (venta con saldo insuficiente y sin fila de saldo, el negativo
      en la API y en la vista, «tengo 5» desde −2, un pedido apartado se entrega aunque el mostrador vendió)
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva)
- [x] Roll-forward/rollback plan documented (`down()` falla si quedó algún saldo negativo: hay que ajustarlo antes)

## Deployment & recovery

1. Preflight: base V3 aprovisionada (`scripts/v3-local.ps1`).
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.inventory_stocks` (`ck_inventory_stocks_balance CHECK (reserved >= 0)`) y
   `\sf app.apply_inventory_movement` (variable `libre`).
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, 2026-12-02.
