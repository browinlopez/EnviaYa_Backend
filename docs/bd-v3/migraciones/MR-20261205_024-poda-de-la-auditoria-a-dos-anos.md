# Migration Review — 2026_12_05_000026 (poda de la auditoría a los dos años)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** hecho 12 de [ADR-009](../adr/ADR-009-finanzas-y-caja.md), decisión del dueño del
  2026-12-05 — rama `feature/v3-poda-de-la-auditoria` → `v3/postgres`
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** una función de trigger que reemplaza a la de `trg_audits_immutable`, una función
  `SECURITY DEFINER` y un `GRANT EXECUTE` (sin DDL de tablas ni datos)
- **Status:** applied (local) — **aprobado por el dueño el 2026-12-05** (retención de dos años)

## Scope and DDL

VERIFIED: `audit.audits` tenía `trg_audits_immutable BEFORE UPDATE OR DELETE` con `app.prevent_mutation()`, que
rechaza toda fila, y el runtime solo tiene `INSERT` y `SELECT (id)`. Por eso `auditoria:podar` no hacía nada en
la V3 y la tabla crecía sin tope (ADR-009 hecho 12). El dueño decidió conservar **dos años**.

```sql
-- El trigger sigue rechazando todo UPDATE y todo DELETE, salvo el de la poda sobre filas de más de dos años.
CREATE FUNCTION audit.guard_audits() RETURNS trigger ...
  IF TG_OP = 'DELETE' AND current_setting('vecipaya.poda_auditoria', true) = 'on'
     AND OLD.created_at < now() - interval '2 years' THEN RETURN OLD; END IF;
  RAISE EXCEPTION 'Historical row is immutable: %' ...
DROP TRIGGER trg_audits_immutable ON audit.audits;
CREATE TRIGGER trg_audits_immutable BEFORE UPDATE OR DELETE ON audit.audits
    FOR EACH ROW EXECUTE FUNCTION audit.guard_audits();

-- Dueño: el migrador. Borra hasta batch_size (1–10000) filas de más de dos años, las más viejas primero.
CREATE FUNCTION audit.prune_audits(batch_size integer DEFAULT 1000) RETURNS integer
    LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, audit ...
REVOKE ALL ON FUNCTION audit.guard_audits(), audit.prune_audits(integer) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION audit.prune_audits(integer) TO vecipaya_app;
```

| Quién | Antes | Después |
|---|---|---|
| Runtime (`vecipaya_app`) | no borra ni cambia auditoría | igual; solo puede llamar `audit.prune_audits`, que borra lo de más de dos años |
| Migrador (dueño) | el trigger le rechaza todo | igual para filas de menos de dos años, aunque ponga la marca; nunca cambia una fila |
| Cualquiera | `UPDATE` rechazado | igual |

**Por qué el plazo está fijo en la base y no es un parámetro:** si la función recibiera los meses, el runtime
podría pedir «cero» y borrar toda la auditoría. Cambiar el plazo es una migración nueva con su revisión.

**Por qué una marca de sesión además del plazo:** el borrado solo pasa dentro de `prune_audits` (que la pone y la
quita en la misma transacción). El runtime puede poner la marca, pero no tiene `DELETE` sobre la tabla; el
migrador, que sí lo tiene, tampoco puede borrar una fila de menos de dos años.

Alternativas descartadas: dar `DELETE` al runtime (podría borrar cualquier fila); partición por mes con `DROP`
de la partición vieja (cambia la tabla y su clave primaria; se puede hacer después si el volumen lo pide); poda a
mano con el migrador (depende de que alguien se acuerde).

## Compatibility and data

- **Existing code compatibility:** `auditoria:podar` (programado el día 1 de cada mes a las 04:00) llama en la V3
  `select audit.prune_audits(?)` en tandas de `--tanda` (100–10000) hasta que devuelve 0. `--meses` no aplica en
  la V3 (el plazo es el de la base) y `--seco` no borra nada. En MySQL sigue igual (24 meses).
- **Data migration/backfill:** no hay. La primera poda real llega en 2028: hoy no hay filas de más de dos años.
- **API impacts:** ninguno.
- **El dinero no se poda:** ventas, pagos, cortes, giros, caja y kardex siguen sin `DELETE` para nadie (MR-016).
  Esto solo toca `audit.audits`.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Bloqueos al borrar | tandas de 1000 por el índice `idx_audits_created_at_auditable_type` | mensual, 04:00, después de la copia diaria |
| Borrar de más | plazo fijo en la función y en el trigger | `integridad.sql`: lo reciente no se borra ni con la marca |
| La copia horaria aún tiene lo podado | 48 h de copias horarias y la política de la diaria | aceptado: la retención es de la base viva |

## Verification

- [x] Aplicada en `vecipaya_v3` y `vecipaya_v3_test`; `migrate:rollback --step=1` y aplicada otra vez.
- [x] `integridad.sql`: 6 casos nuevos (lo reciente no se borra ni con la marca; no se cambia; la app no borra sin
      la función; tanda fuera de rango rechazada; la app poda con la función; borra lo viejo y deja lo reciente).
- [x] `tests/V3/Identidad/PodaDeLaAuditoriaTest.php`: el comando borra lo de 25 meses y deja lo de 23; en seco no
      borra; el runtime sigue sin poder borrar directo.
- [x] `down()` vuelve a poner `app.prevent_mutation()` en el trigger y borra las dos funciones.
- [ ] Applied on pre-migration representative dataset — no aplica (no hay filas de más de dos años).

## Deployment & recovery

1. Preflight: ninguno (el runtime ya existe).
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\df+ audit.prune_audits`, `\dft audit.audits` y `database/v3/integridad.sql`.
4. Failure response: `migrate:rollback` de la migración; la auditoría vuelve a ser inmutable del todo.

**Human approval:** dueño del producto, 2026-12-05 (retención de dos años).
