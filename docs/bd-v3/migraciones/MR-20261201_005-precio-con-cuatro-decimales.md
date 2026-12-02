# Migration Review — 2026_12_01_000007 (precio de la oferta con cuatro decimales)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** PR «feat: catálogo e inventario sobre la V3» (módulo 3.3, rama `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** type widening (`numeric(16,2)` → `numeric(16,4)`), con vista y trigger recreados
- **Status:** applied (local) — pedida por el dueño el 2026-12-01 (hecho 2 de
  [ADR-004](../adr/ADR-004-catalogo-e-inventario.md))

## Scope and DDL

La libra se guarda en gramos (ADR-004, decisión 1). Con 2 decimales, su precio por gramo solo vuelve
exacto en múltiplos de 5 pesos por libra (9.002 la libra volvía 9.000). Con 4 decimales vuelve exacto:
9.002 / 500 = 18,004.

```sql
DROP VIEW app.v_inventory_availability;
DROP TRIGGER trg_business_products_price_history ON app.business_products;
ALTER TABLE app.business_products ALTER COLUMN price TYPE numeric(16,4);
ALTER TABLE app.product_price_history
    ALTER COLUMN old_price TYPE numeric(16,4),
    ALTER COLUMN new_price TYPE numeric(16,4);
CREATE TRIGGER trg_business_products_price_history AFTER UPDATE OF price ON app.business_products
    FOR EACH ROW EXECUTE FUNCTION app.record_product_price();
CREATE VIEW app.v_inventory_availability WITH (security_invoker=true) AS … -- la misma de schema_full.sql
```

- VERIFIED con `pg_depend`: la única vista que lee `business_products.price` es
  `v_inventory_availability`; nada depende de `product_price_history`. El trigger
  `AFTER UPDATE OF price` impide cambiar el tipo, así que se suelta y se crea igual.
- El historial sube a 4 decimales a la vez: con 2, dos precios que solo difieren en el tercer o cuarto
  decimal quedarían iguales y romperían `ck_product_price_history_prices` (`old_price <> new_price`).
- Los CHECK de `price` (`>= 0`, `<> 'NaN'`) no dependen de la escala y siguen igual.
- La vista se recrea con `security_invoker=true`; sus privilegios vuelven por los privilegios por
  defecto del esquema (VERIFIED con `\dp`: `vecipaya_app=arwd`).

## Compatibility and data

- **Existing code compatibility:** `CatalogoDeProductos::columnasDeLaOferta` redondea a 4 decimales; el
  modelo (`OfertaComoAntes`) y `ProductosDelPanel` siguen publicando el precio con 2 decimales.
- **Data migration/backfill:** no hay; ensanchar la escala no cambia ningún valor.
- **Pendiente del módulo 3.4:** `sale_items.unit_price` sigue en `numeric(16,2)`; el precio por gramo de
  una libra se redondeará al copiarlo a la línea si no se ensancha también.
- **API impacts:** ninguno.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `ALTER TYPE` reescribe `business_products` y `product_price_history` con `ACCESS EXCLUSIVE` | base nueva y vacía; en producción, ventana de mantenimiento |
| Long-running operation | < 0,6 s (VERIFIED local) | — |
| Index growth | Ninguno sobre `price` | — |
| Replication/WAL | No aplica | — |

## Verification

- [x] Applied from empty database in CI (`scripts/v3-local.ps1` en local; el flujo de CI la aplica)
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva)
- [x] Positive/negative integrity tests pass (`integridad.sql` 28/28 tras aplicarla)
- [x] `down()` probado en `vecipaya_v3_test` (vuelve a 16,2) y aplicada otra vez
- [x] Prueba `tests/V3/Catalogo/InventarioTest`: 9.002 y 9.003 la libra vuelven exactos, con su historial
- [ ] Key queries checked if affected — pendiente de volumen (NEEDS_EVIDENCE)
- [x] Roll-forward/rollback plan documented (`down()` vuelve a `numeric(16,2)`; redondea lo que tenga 4 decimales)

## Deployment & recovery

1. Preflight: base V3 aprovisionada (`scripts/v3-local.ps1`).
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.business_products` (`price numeric(16,4)` y el trigger), `\d+ app.v_inventory_availability`, `\dp`.
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, al aprobar el PR.
