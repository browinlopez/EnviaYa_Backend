# Migration Review — 2026_12_03_000020 (saldo de efectivo en el corte)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** corrección del corte del domiciliario (rama `fix/v3-el-corte-del-domiciliario-no-cobra-dos-veces` → `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** dos columnas nuevas, nulas, sin default
- **Status:** applied (local) — corrección aprobada por el dueño; porta el arreglo de `Devs`

## Scope and DDL

VERIFIED: el corte del domiciliario restaba todo el efectivo recaudado en sus ventas y no miraba lo
consignado ni lo entregado en el mostrador (ADR-009 hecho 7). Ahora cobra el cambio del saldo del libro
(`v_courier_cash_balances`) desde su corte anterior, y para eso guarda de dónde partió.

```sql
ALTER TABLE app.settlements
    ADD COLUMN cash_balance numeric(16,2),
    ADD COLUMN cash_charged numeric(16,2);
```

- `cash_balance`: saldo del libro al generar el corte del domiciliario. Null en los de la tienda y en los
  cortes anteriores al arreglo, que por eso no sirven de punto de partida.
- `cash_charged`: lo que el corte le cobró por efectivo. Viaja restando dentro de `carried_in`, porque
  `guard_settlement` exige neto = renglones + arrastre (igual que el mostrador, ADR-009 hecho 5).

## Compatibility and data

- **Existing code compatibility:** `guard_settlement` no cambia; las columnas se escriben en borrador.
- **Data migration/backfill:** no hay. `v3:migrar-datos` copia las dos columnas cuando MySQL las trae.
- **API impacts:** la ficha del corte agrega `cash_balance` y `cash_charged`; `carried_in` las incluye.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `ADD COLUMN` nulo sin default: solo metadatos, instantáneo | ninguna |

## Verification

- [x] Aplicada en `vecipaya_v3_test`; `\d app.settlements` muestra las dos columnas.
- [x] Pruebas `tests/V3/Finanzas/LiquidacionesYGirosTest` (lo entregado no se cobra dos veces; la
      consignación de después salda el rojo anterior; el corte se aprueba con el guard).
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.settlements`.
4. Failure response: `migrate:rollback` de la migración.

**Human approval:** dueño del producto (corrección del cobro doble).
