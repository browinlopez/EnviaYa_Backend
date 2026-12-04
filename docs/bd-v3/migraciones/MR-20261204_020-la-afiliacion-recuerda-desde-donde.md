# Migration Review — 2026_12_04_000022 (la afiliación recuerda desde dónde)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** regla del dueño del 2026-12-04 ([ADR-003](../adr/ADR-003-negocios-y-territorio.md),
  hecho del 2026-12-04) — rama `feature/v3-afiliacion-por-ubicacion` → `v3/postgres`
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** una columna nullable, una FK y un índice en `app.business_customers`
- **Status:** applied (local) — aprobado por el dueño (2026-12-04)

## Scope and DDL

VERIFIED: la afiliación era «tres por tipo de negocio en cualquier parte». La regla nueva: solo tiendas que
llegan a la dirección de la persona, y tres por tipo alrededor de cada dirección guardada. La afiliación
guarda la dirección desde la que se hizo.

```sql
ALTER TABLE app.business_customers
    ADD COLUMN address_id bigint,
    ADD CONSTRAINT fk_business_customers_address_id FOREIGN KEY (address_id)
        REFERENCES app.user_addresses (id) ON DELETE SET NULL;
CREATE INDEX idx_business_customers_address_id ON app.business_customers (address_id);
```

- Nullable: las afiliaciones de antes no tienen dirección y se respetan tal cual.
- `ON DELETE SET NULL`: la app no borra direcciones (las retira con `status = 0`); si alguien las borra a
  mano, la afiliación sigue viva. Retirar una dirección libera sus cupos pero no desafilia a nadie.
- El tope se cuenta por cobertura y no por esta columna (ver ADR-003): la columna es la huella de desde
  dónde se hizo, no la clave del cupo. Por eso no lleva UNIQUE ni CHECK.

Alternativa descartada: contar el cupo por `address_id`. Una tienda que llega a Casa y a «Donde mi mamá»
contaría solo en una de las dos y se podrían juntar seis tiendas alrededor de la misma casa.

## Compatibility and data

- **Existing code compatibility:** `AfiliacionPorUbicacion` decide y `AffiliationController` (`AfiliationUser`,
  `toggleBusinesses`) y `ClientesDelNegocioController::afiliar` guardan la dirección. Igual que en Devs.
- **Data migration/backfill:** no hay en la V3 (base nueva). En el corte, `v3:migrar-datos` lleva
  `business_user_affiliations.address_id` de MySQL; sin la columna en el origen queda nula. El paso
  `negocios` ahora inserta los clientes **después** de las direcciones, para que la FK se cumpla.
- **API impacts:** aditivos, iguales a los de Devs: `address_id` opcional en `AfiliationUser`, `address_id`
  en la afiliación creada, y el 422 trae `reason` (`fuera_de_cobertura`, `tope_por_tipo`, `sin_direccion`).

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `ADD COLUMN` sin valor por defecto no reescribe la tabla | tabla pequeña |
| FK | valida filas existentes, todas con `address_id` nulo | sin costo |

## Verification

- [x] Aplicada en una base de pruebas propia (`vecipaya_v3_afil_test`); `migrate:rollback --step=1` y aplicada otra vez.
- [x] `integridad.sql`: 74 casos, todos pasan.
- [x] Pruebas `tests/V3/Negocios/AfiliacionPorUbicacionTest.php`, `AfiliacionesTest.php` y
  `tests/V3/Migracion/MigracionDeDatosTest.php`; suite V3 completa (363).
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.business_customers`.
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, 2026-12-04.
