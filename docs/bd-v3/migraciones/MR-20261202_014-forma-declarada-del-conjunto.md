# Migration Review — 2026_12_02_000016 (forma declarada del conjunto)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** módulo 3.7 «conjuntos y comunicación» (rama `feature/v3-conjuntos` → `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** tres columnas nuevas, anulables o con valor por defecto, con su CHECK
- **Status:** applied (local) — **pendiente del OK del dueño** (hecho 2 de
  [ADR-008](../adr/ADR-008-conjuntos-y-comunicacion.md))

## Scope and DDL

VERIFIED en MySQL: `residential_complexes` guarda cuántas torres tiene el conjunto, cuántos apartamentos
por torre (`towers_count`, `apartments_per_tower`) y una población estimada (`people_count`). De ahí salen
la validación de la torre al registrarse, las «unidades» y la penetración del tablero del conjunto, la
solicitud de cambio de forma (`complex_change_requests.towers_before/apartments_before`) y el formulario
del panel. VERIFIED en la V3: la tabla no las tiene, y `complex_towers` / `complex_units` solo nacen
cuando un vecino guarda su dirección (ADR-003 §3), así que no dicen cuántas hay de verdad.

```sql
ALTER TABLE app.residential_complexes
    ADD COLUMN towers_count smallint,
    ADD COLUMN apartments_per_tower smallint,
    ADD COLUMN people_count integer NOT NULL DEFAULT 0;
ALTER TABLE app.residential_complexes
    ADD CONSTRAINT ck_residential_complexes_towers_count_positive
        CHECK (towers_count IS NULL OR towers_count > 0),
    ADD CONSTRAINT ck_residential_complexes_apartments_per_tower_positive
        CHECK (apartments_per_tower IS NULL OR apartments_per_tower > 0),
    ADD CONSTRAINT ck_residential_complexes_people_count_nonnegative
        CHECK (people_count >= 0);
```

Alternativa descartada: contar `complex_towers` y el máximo de `complex_units` por torre. Daría «2 torres»
en un conjunto de 8 mientras solo dos tengan vecinos registrados, y rompería la validación de la torre y la
penetración.

## Compatibility and data

- **Existing code compatibility:** el modelo `ResidentialComplex` y el panel leen y escriben las tres con el
  mismo nombre de MySQL; nada más las toca.
- **Data migration/backfill:** no hay (base nueva). En el corte se copian tal cual de MySQL.
- **API impacts:** ninguno: la API ya publicaba `towers_count`, `apartments_per_tower` y `people_count`.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `ALTER TABLE ... ADD COLUMN` con valor por defecto constante no reescribe la tabla en PG 16 | tabla pequeña (decenas de conjuntos) |

## Verification

- [x] Aplicada en `vecipaya_v3` y `vecipaya_v3_test`; `\d app.residential_complexes` muestra las columnas.
- [x] `down()` probado (`migrate:rollback --step=2` junto con la 000017) y aplicada otra vez.
- [x] `integridad.sql`: rechaza cero torres y acepta la forma declarada.
- [x] Pruebas `tests/V3/Conjuntos` (residentes y unidades, cambio de forma, panel interno).
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.residential_complexes` y `database/v3/integridad.sql`.
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** pendiente (dueño del producto).
