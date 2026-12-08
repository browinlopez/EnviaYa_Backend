# Cambios al `schema_full.sql` entregado

`database/v3/schema_full.sql` es el archivo entregado el 2026-12-01 con estos ajustes, cada uno con
su motivo. Cualquier otro cambio va en una migración nueva, no aquí.

| # | Línea | Original | Ahora | Por qué |
|---|---|---|---|---|
| 1 | 5 | `CREATE SCHEMA app;` | `CREATE SCHEMA IF NOT EXISTS app;` | El aprovisionamiento crea el esquema antes de migrar, porque Laravel guarda ahí su tabla `migrations`. |
| 2 | 6 | `CREATE SCHEMA audit;` | `CREATE SCHEMA IF NOT EXISTS audit;` | Igual que `app`, con el mismo dueño. |
| 3 | 1386 | `CREATE TABLE app.migrations (` | `CREATE TABLE IF NOT EXISTS app.migrations (` | Laravel la crea primero (`migrate:install`) y queda la suya: `id serial`, sin el CHECK `id >= 0`. |

## Lo que se verificó (VERIFIED, 2026-12-01)

- Carga sin errores con `ON_ERROR_STOP` en PostgreSQL 16.15: 143 tablas, 13 vistas,
  1.316 columnas, 295 FK, 609 CHECK, 40 funciones, 108 triggers y 578 índices.
- `integridad.sql`: 28 de 28 casos pasan, incluidos los de permisos con el rol de la app.

## Hallazgo

El saldo de `inventory_stocks` **sí** se puede escribir a mano con el dueño o con el superusuario:
lo protege el privilegio, no el esquema. Por eso el runtime no tiene `UPDATE` sobre esa tabla
(migración `…_permisos_del_runtime`) y la prueba lo comprueba con ese rol.
