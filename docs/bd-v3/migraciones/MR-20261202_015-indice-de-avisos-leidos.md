# Migration Review — 2026_12_02_000017 (índice de avisos leídos)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** módulo 3.7 «conjuntos y comunicación» (rama `feature/v3-conjuntos` → `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** un índice parcial nuevo
- **Status:** applied (local) — la poda está aprobada en [ADR-008](../adr/ADR-008-conjuntos-y-comunicacion.md) §3;
  el índice, **pendiente del OK del dueño** (hechos de ADR-008)

## Scope and DDL

ADR-008 §3: «avisos leídos de más de 90 días se borran con una tarea programada». VERIFIED en la V3:
`notifications` solo tiene índice por `user_id`. La poda diaria (`avisos:podar`) filtra
`is_read AND notified_at < corte`; sin índice recorre la tabla entera, y es la tabla que más crece.

```sql
CREATE INDEX idx_notifications_notified_at_read ON app.notifications (notified_at) WHERE is_read;
```

Parcial: los no leídos nunca se podan, así que no entran al índice.

## Compatibility and data

- **Existing code compatibility:** ninguna escritura cambia; la campana sigue leyendo por `user_id`.
- **Data migration/backfill:** no hay.
- **API impacts:** ninguno.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `CREATE INDEX` bloquea escrituras en `notifications` mientras se arma (base nueva, vacía) | en una base con datos, `CREATE INDEX CONCURRENTLY` fuera de transacción |

## Verification

- [x] Aplicada en `vecipaya_v3` y `vecipaya_v3_test`; `\d app.notifications` muestra el índice.
- [x] `down()` probado y aplicada otra vez.
- [x] Pruebas `tests/V3/Comunicacion/AvisosTest` (la poda borra solo lo leído de más de 90 días).
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.notifications`.
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** pendiente (dueño del producto).
