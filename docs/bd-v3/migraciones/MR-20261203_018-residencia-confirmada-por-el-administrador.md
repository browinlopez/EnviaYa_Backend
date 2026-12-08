# Migration Review — 2026_12_03_000020 (residencia confirmada por el administrador)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** decisión del dueño del 2026-12-02 (ADR-008, nota final) — rama
  `feature/v3-residencia-confirmada` → `v3/postgres`
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** tres columnas nuevas (una con valor por defecto), un CHECK, una FK, un índice
  parcial y la vista `v_complex_active_residents` con una columna más al final
- **Status:** applied (local) — aprobado por el dueño (2026-12-02)

## Scope and DDL

VERIFIED: hasta hoy la residencia era autodeclarada. Quien guardaba una dirección con torre y apartamento
abría una membresía en `complex_unit_memberships` y desde ese momento recibía y contestaba las visitas de
ese apartamento. La decisión: la dirección se sigue guardando al instante y sirve para pedir, pero solo
autoriza visitas cuando el administrador del conjunto (rol 5) confirma la residencia.

```sql
ALTER TABLE app.complex_unit_memberships
    ADD COLUMN confirmation_status text NOT NULL DEFAULT 'confirmed',
    ADD COLUMN reviewed_by bigint,
    ADD COLUMN reviewed_at timestamptz;
ALTER TABLE app.complex_unit_memberships
    ALTER COLUMN confirmation_status SET DEFAULT 'pending',
    ADD CONSTRAINT ck_complex_unit_memberships_confirmation_status
        CHECK (confirmation_status IN ('pending','confirmed','rejected')),
    ADD CONSTRAINT fk_complex_unit_memberships_reviewed_by
        FOREIGN KEY (reviewed_by) REFERENCES app.users(id) ON DELETE RESTRICT;
CREATE INDEX idx_complex_unit_memberships_pending ON app.complex_unit_memberships (complex_unit_id)
    WHERE ended_at IS NULL AND confirmation_status = 'pending';
CREATE OR REPLACE VIEW app.v_complex_active_residents ... -- + m.confirmation_status al final
```

- Las filas que ya existen quedan `confirmed` (el `DEFAULT` del `ADD COLUMN`); las nuevas nacen `pending`
  (el `DEFAULT` final). Así lo que se olvide de decir el estado queda por confirmar, nunca confirmado.
- La confirmación va en la membresía y no en la dirección: es la residencia lo que se confirma, y dos
  direcciones en el mismo apartamento ya son una sola membresía (ADR-008 hecho 2).
- Vocabulario en inglés en la base, español en la API (`pendiente`, `confirmada`, `rechazada`), como el
  hecho 4 del ADR-008.

Alternativas descartadas: una tabla aparte de solicitudes de residencia (duplicaría la membresía y su
ciclo de vida); una columna en `user_addresses` (se confirmaría la dirección, no la residencia).

## Compatibility and data

- **Existing code compatibility:** `ResidenciaDelVecino` abre la membresía `pending`, o `confirmed` si la
  última membresía de esa persona en ese apartamento lo estaba (volver a guardar la misma dirección no
  le vuelve a pedir nada al administrador). `AutorizacionDelResidente` y `porteria/visitas` solo cuentan
  las `confirmed`.
- **Data migration/backfill:** no hay en la V3 (base nueva). En el corte, `v3:migrar-datos` lleva
  `user_address.residency_state` de MySQL (`confirmada → confirmed`, `pendiente → pending`,
  `rechazada → rejected`), con `residency_reviewed_by/at`. Sin la columna en el origen todos quedan
  `confirmed`, como el backfill de MySQL. Si dos direcciones del mismo apartamento discrepan, gana la más
  estricta (`rejected` > `pending` > `confirmed`).
- **API impacts:** aditivos, iguales a los de Devs: `GET /v1/conjunto/residentes/por-confirmar`,
  `POST /v1/conjunto/residentes/{address_id}/confirmar|rechazar`, `residencia` en `GET /v1/porteria/visitas`,
  `residency_state` en las direcciones y en el detalle de residentes (con su `address_id`).

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `ADD COLUMN` con valor por defecto constante no reescribe la tabla en PG 16 | tabla pequeña |
| Vista | `CREATE OR REPLACE VIEW` solo añade una columna al final | conserva permisos |

## Verification

- [x] Aplicada en una copia de `vecipaya_v3_test`; `migrate:rollback --step=1` y aplicada otra vez.
- [x] `integridad.sql`: la membresía nueva nace `pending`, rechaza un estado inventado y acepta la
  confirmación (66 casos).
- [x] Pruebas `tests/V3/Conjuntos/ResidenciaConfirmadaTest.php` y `tests/V3/Migracion/TransformacionesTest.php`;
  suite V3 completa.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.complex_unit_memberships` y `database/v3/integridad.sql`.
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** dueño del producto, 2026-12-02.
