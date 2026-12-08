# Migration Review — 2026_12_03_000021 (auditoría de solo lectura para el panel)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** alternativa del hecho 15 de [ADR-009](../adr/ADR-009-finanzas-y-caja.md) — rama
  `feat/v3-auditoria-de-solo-lectura` → `v3/postgres`
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** una función, una vista de solo lectura y sus permisos; un rol nuevo sin login en
  `aprovisionar.sql` (sin DDL de tablas)
- **Status:** applied (local) — **pendiente del OK del dueño**

## Scope and DDL

VERIFIED: la migración 000002 le dio al rol de la app solo `INSERT` y `SELECT (id)` sobre `audit.audits`. Por
eso `GET /v1/admin/audits` respondía en la V3 la forma de siempre vacía con `unavailable: true` (ADR-009
hecho 15). La auditoría guarda el antes y el después de cada cambio; el trigger `trg_audits_sanitize` ya quita
al insertar las claves que casan con `audit.sanitize_payload` (`password`, `token`, `secret`,
`authorization`, `credential`, `recovery`, `card_number`, `cvv`, `payload`, `response`…) y borra la `url`.

```sql
-- aprovisionar.sql (superusuario): el migrador es NOCREATEROLE y no puede crearlo.
CREATE ROLE vecipaya_lector_auditoria NOLOGIN;
GRANT vecipaya_lector_auditoria TO vecipaya_app;

-- migración 000021 (migrador, dueño de audit.audits)
CREATE FUNCTION audit.redact_for_panel(value jsonb) ...  -- quita (^|_)(pin|otp|totp|hash|two_factor)(_|$)
CREATE VIEW audit.audits_panel WITH (security_barrier = true) AS
SELECT a.id, a.user_id, a.event, a.auditable_type, a.auditable_id,
    audit.redact_for_panel(audit.sanitize_payload(a.old_values)) AS old_values,
    audit.redact_for_panel(audit.sanitize_payload(a.new_values)) AS new_values,
    a.url, a.ip_address, a.created_at
FROM audit.audits a;
REVOKE ALL ON audit.audits_panel FROM PUBLIC;
GRANT SELECT ON audit.audits_panel TO vecipaya_lector_auditoria;
GRANT EXECUTE ON FUNCTION audit.sanitize_payload(jsonb), audit.redact_for_panel(jsonb)
    TO vecipaya_lector_auditoria;
```

| Columna de `audit.audits` | En la vista | Motivo |
|---|---|---|
| `id`, `event`, `auditable_type`, `auditable_id`, `created_at` | sí | lista, filtros, orden y resumen del panel |
| `user_id` | sí | nombre y correo de quien cambió (join con `users`) y «personas» del resumen |
| `old_values`, `new_values` | filtrados | se vuelven a pasar por `sanitize_payload` (filas de antes del trigger o de un cambio en su lista) y además se quitan PIN, OTP/TOTP, hashes y lo del segundo factor, en todos los niveles |
| `url`, `ip_address` | sí | los muestra el panel; la `url` ya llega vacía por el trigger |
| `user_type`, `user_agent`, `tags`, `updated_at` | no | el panel no los usa |

**Por qué una vista y un rol, y no una función `SECURITY DEFINER`:** el listado del panel filtra, busca,
ordena, pagina y resume con `ListadoPaginado` sobre un query builder; con una vista el controlador solo
cambia de tabla y la consulta sigue en SQL (índices de `audit.audits` incluidos). Una función obligaría a
pasarle cada filtro y orden como parámetro y a reescribir el listado. La vista la ejecuta su dueño (el
migrador), así que el runtime no necesita ningún permiso sobre la tabla. `security_barrier` deja fijo que un
filtro que se agregue a la vista no se pueda saltar con una función que filtre datos.

**Por qué un rol aparte:** el permiso de leer la auditoría queda con nombre propio, se ve en `\du` y se
quita sin tocar el runtime (`REVOKE vecipaya_lector_auditoria FROM vecipaya_app`). El migrador no puede
crear roles (`NOCREATEROLE`), así que lo crea `aprovisionar.sql`, que ya corre antes de migrar en local, en
la CI y en el corte; la migración falla con un mensaje claro si el rol no existe.

Alternativas descartadas: `GRANT SELECT` del runtime sobre `audit.audits` (expondría los valores crudos y
`user_agent`); una función `SECURITY DEFINER` (ver arriba); cambiar la lista de `sanitize_payload`
(cambiaría lo que se guarda, otro objetivo).

## Compatibility and data

- **Existing code compatibility:** `AuditoriaApiController` lee `audit.audits_panel` cuando la conexión es
  PostgreSQL y la tabla de `config('audit.drivers.database.table')` en MySQL, como antes. Si el runtime no
  tiene el permiso de la vista (o no existe), responde como hasta hoy: vacía con `unavailable: true`.
- **Data migration/backfill:** no hay.
- **API impacts:** ninguno en la forma: `data` con las mismas claves (`id`, `event`, `auditable_type`,
  `auditable_id`, `old_values`, `new_values`, `url`, `ip_address`, `created_at`, `user_name`, `user_email`),
  `summary` y `meta`. En la V3 vuelve a traer filas y ya no trae `unavailable`.
- **Retención:** la vista no la cambia. **El plazo de retención de la auditoría sigue pendiente de decisión
  del dueño** (ADR-009 hecho 12).

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Rol sin crear antes de migrar | la migración falla con «Falta el rol vecipaya_lector_auditoria» | correr `aprovisionar.sql` (idempotente) y migrar otra vez |
| Una clave sensible nueva que no case con ninguna lista | el runtime solo ve lo que deja la vista | agregarla a `redact_for_panel` en una migración nueva |
| Costo del filtrado | dos funciones por fila, solo en las filas de la página | el resumen cuenta sin tocar los JSON |

## Verification

- [x] Aplicada en `vecipaya_v3_au` y `vecipaya_v3_test_au` (`scripts/v3-local.ps1`); `migrate:rollback --step=1`
      y aplicada otra vez.
- [x] `integridad.sql`: 8 casos nuevos con el rol de la app (lee la vista; no lee los valores de la tabla, no
      la cambia, no la vacía; no escribe, cambia ni borra por la vista; la vista no muestra contraseña,
      tokens, secretos ni PIN). 74 de 74 pasan.
- [x] `tests/V3/Identidad/AuditoriaDelPanelTest.php`: el administrador lista filas sin claves sensibles, quien
      no es administrador recibe 403 y el rol de la app sigue sin `SELECT` sobre `audit.audits`.
- [x] `down()` borra la vista y la función y le quita al lector el `EXECUTE` de `sanitize_payload`.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: `aprovisionar.sql` con el superusuario (crea `vecipaya_lector_auditoria` y se lo da al runtime).
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\dp audit.audits_panel` y `database/v3/integridad.sql`.
4. Failure response: `migrate:rollback` de la migración; el panel vuelve a `unavailable: true`.

**Human approval:** pendiente del dueño del producto.
