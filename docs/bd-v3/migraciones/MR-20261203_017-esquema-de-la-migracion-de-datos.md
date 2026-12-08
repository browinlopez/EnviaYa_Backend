# Migration Review — 2026_12_03_000019 (esquema `migracion`)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** migración de datos (rama `feature/v3-migracion-de-datos` → `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** esquema nuevo con tres tablas de trazabilidad
- **Status:** applied (local) — **pendiente del OK del dueño** ([ADR-010](../adr/ADR-010-migracion-de-datos.md))

## Scope and DDL

`v3:migrar-datos` necesita anotar qué pasos terminó (para retomar sin repetir), cómo cambió un id (mostrador →
`sales`) y qué encontró raro en el origen. Va en un esquema aparte, `migracion` (nombre pedido por el dueño),
del migrador y sin permisos para el runtime: la app no lo lee.

```sql
CREATE SCHEMA IF NOT EXISTS migracion;
REVOKE ALL ON SCHEMA migracion FROM PUBLIC;
CREATE TABLE migracion.steps (name text PK, started_at, finished_at, row_count, details jsonb);
CREATE TABLE migracion.id_map (entity, source_table, source_id, target_id; PK (entity, source_table, source_id),
                               UNIQUE (entity, target_id));
CREATE TABLE migracion.findings (id identity PK, step, entity, source_id, kind, decision, created_at);
CREATE INDEX idx_findings_step_kind ON migracion.findings (step, kind);
```

`findings` guarda ids y textos fijos, nunca datos de una persona.

## Compatibility and data

- **Existing code compatibility:** nada en `app` cambia; los privilegios por defecto del runtime son solo de `app`.
- **Data migration/backfill:** es el soporte del backfill (ver `docs/bd-v3/MIGRACION-DE-DATOS.md`).
- **API impacts:** ninguno.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | tablas nuevas, vacías | ninguno |
| Datos personales | solo ids y conteos | revisado en `Contexto::hallazgo` y en el informe |

## Verification

- [x] Aplicada en `vecipaya_v3_etl` y `vecipaya_v3_test`; el runtime no tiene `USAGE` sobre `migracion`.
- [x] `down()` borra las tablas y el esquema.
- [x] Pruebas `tests/V3/Migracion` (pasos anotados, repetir no duplica).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\dt migracion.*`.
4. Failure response: `migrate:rollback` de la migración o recrear la base.
5. Después del corte: el esquema se puede archivar (`pg_dump -n migracion`) y borrar con otra migración.

**Human approval:** pendiente (dueño del producto).
