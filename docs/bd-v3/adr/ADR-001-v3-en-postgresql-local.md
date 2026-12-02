# ADR-001: La V3 entra por PostgreSQL local, con Laravel como único runner

- **Status:** approved
- **Date:** 2026-12-01
- **Owner/approver:** dueño del producto
- **Related change/ticket:** PR «chore: base V3 en PostgreSQL local»
- **Review date:** al terminar el primer módulo (identidad)

## Context

- VERIFIED: el backend corre sobre MySQL con 109 tablas. La V3 (143 tablas, PostgreSQL) es un
  rediseño incompatible: pedidos y mostrador se unen en `sales`, el inventario pasa a kardex y los
  roles a membresías por ámbito.
- VERIFIED: no se entregaron los archivos de mapeo (`mapping_v2_v3.csv`, `mapping_values.csv`) ni
  las pruebas (`integrity_tests.sql`) que cita la guía.
- La app publicada no puede romperse.

## Alternatives considered

1. **Pasar la base de hoy tal cual a PostgreSQL y luego evolucionar.** Funciona antes, pero repite
   el modelo que la V3 corrige y obliga a migrar dos veces.
2. **V3 en local y el backend módulo a módulo, sin cambiar la API.** Más trabajo al principio, pero
   cada módulo deja la base nueva sirviendo de verdad.
3. **Esperar a tener todo el backend reescrito.** Un corte grande y sin verificación intermedia.

## Decision

Opción 2. La V3 vive en un contenedor propio (`vecipaya-pg`, PostgreSQL 16) y en la CI. El esquema
lo aplica una migración de Laravel (`database/migrations_v3`), que es el único runner. Antes de
cada módulo se presenta una hoja de decisión y el dueño decide.

## Consequences and risks

- Mientras dure la adopción conviven MySQL (producción) y la V3 (local).
- `app.migrations` queda con la definición de Laravel y no con la de la V3 (ver
  [CAMBIOS](../CAMBIOS-AL-ESQUEMA.md)).
- El mapeo tabla a tabla se construye aquí: [MAPEO-V2-V3](../MAPEO-V2-V3.md).

## Validation and rollback/recovery

- CI «Base V3 sobre PostgreSQL»: migra desde cero, repite sin cambios, carga los catálogos y corre
  `integridad.sql`.
- Local: `scripts/v3-local.ps1` es idempotente. Para recuperar, se borra el volumen
  `vecipaya-pgdata` y se vuelve a correr el script (solo hay datos sintéticos).

## Standard exception (if any)

- **Rule waived:** §2 (tablas en plural), solo para las tablas de infraestructura de Laravel.
- **Approved by:** dueño del producto
- **Scope/expiry:** mientras se use Laravel.
