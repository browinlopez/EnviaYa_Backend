# Migration Review — 2026_12_04_000024 (no se anula el corte del que parte otro)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** revisión independiente del 2026-12-04, hallazgo alto 3
  ([ADR-009](../adr/ADR-009-finanzas-y-caja.md), hecho 4) — rama `fix/v3-anular-corte-del-que-depende-otro` → `v3/postgres`
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** reemplazo de una función de trigger, sin tocar datos
- **Status:** applied (local)

## Scope and DDL

VERIFIED: el corte nocturno (`liquidaciones:diarias`) deja un borrador por día. El corte nuevo arrastra el
rojo del anterior (`carried_from_id`) y el del domiciliario parte de su `cash_balance`, también si es
borrador. Anular el de ayer después de generar el de hoy:

- tienda: sus ventas se sueltan y vuelven a entrar en otro corte, pero su rojo ya está dentro del de hoy
  (`carried_in`): la deuda se cobra dos veces;
- domiciliario: el de hoy cobró solo el efectivo desde el saldo de ayer; anulado ayer, ese efectivo no lo
  cobra ningún corte.

`CREATE OR REPLACE FUNCTION app.guard_settlement()`: igual que antes más una regla. Pasar a `cancelled` se
rechaza (23514) si hay otro corte vivo (no `cancelled`) que lo arrastra (`carried_from_id`), o, en un corte
del domiciliario con saldo, otro corte posterior del mismo domiciliario con saldo. Se anula primero el más
nuevo. `LiquidacionService::anular` hace la misma comprobación y responde 422 con un mensaje claro.

Alternativa descartada: que el arrastre y el punto de partida del efectivo solo miren cortes aprobados. Con
borradores diarios, el de hoy volvería a cobrar el efectivo de ayer y, al aprobar los dos, se cobraría dos
veces.

## Compatibility and data

- **Existing code compatibility:** el panel ya mostraba 422 en `PUT state=3`; `DELETE` ahora también.
- **Data migration/backfill:** ninguno.
- **API impacts:** anular un borrador del que partió otro responde 422 en vez de 200.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `CREATE OR REPLACE` toma un bloqueo corto del catálogo | sin reescritura de tablas |
| Costo | un `EXISTS` sobre `settlements` al anular | pocas filas por destinatario |

## Verification

- [x] Aplicada en la base local y en la de pruebas; `migrate:rollback --step=1` y aplicada otra vez.
- [x] `integridad.sql`: 2 casos nuevos (81).
- [x] `tests/V3/Finanzas/AnularCorteDelQueDependeOtroTest.php`; suite V3 completa.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\sf app.guard_settlement`.
4. Failure response: `migrate:rollback` de la migración (vuelve a la función anterior).
