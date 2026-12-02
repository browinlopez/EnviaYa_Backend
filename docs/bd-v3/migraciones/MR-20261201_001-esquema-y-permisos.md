# Migration Review — 2026_12_01_000001 y 000002

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16.15
- **Ticket / author / reviewer:** PR «chore: base V3 en PostgreSQL local»
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** additive (base nueva y vacía)
- **Status:** applied (local y CI)

## Scope and DDL

- `000001_crear_esquema_v3`: aplica `database/v3/schema_full.sql` (143 tablas, 13 vistas,
  40 funciones, 108 triggers). Corre fuera de la transacción de Laravel porque el archivo trae la
  suya.
- `000002_permisos_del_runtime`: `vecipaya_app` lee y escribe en `app`, salvo saldos de inventario,
  historial de estados, historial de precios, catálogo de roles y permisos, y `migrations`. En
  `audit.audits` solo inserta.

## Compatibility and data

- **Existing code compatibility:** todavía ninguna parte del código usa estas conexiones.
- **Data migration/backfill:** no hay; solo catálogos de referencia (`semilla_referencia.sql`).
- **Constraints/tenant isolation:** verificadas en `integridad.sql`.
- **API impacts:** ninguno.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | Base vacía | — |
| Long-running operation | Segundos (VERIFIED local) | — |
| Index growth | 578 índices sobre tablas vacías | Medir con volumen antes de producción |
| Replication/WAL | No aplica | — |

## Verification

- [x] Applied from empty database in CI
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva)
- [x] Positive/negative integrity tests pass (28/28)
- [x] Roles tests pass (permisos del runtime en `integridad.sql`)
- [ ] Key queries checked if affected — pendiente de volumen
- [x] Backup/restoration path known (local: recrear)
- [x] Roll-forward/rollback plan documented (ADR-001)

## Deployment & recovery

1. Preflight: Docker abierto; variables `DB_V3_*` en el `.env`.
2. Apply: `scripts/v3-local.ps1`.
3. Postflight: el script corre `integridad.sql`; la app entra como `vecipaya_app`.
4. Failure response: borrar el volumen `vecipaya-pgdata` y repetir.

**Human approval:** dueño del producto, al aprobar el PR.
