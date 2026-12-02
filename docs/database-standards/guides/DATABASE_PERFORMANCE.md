# Database Performance — rendimiento medible

**Depende de:** [norma maestra](../POSTGRESQL_STANDARDS.md). El objetivo es responder a cargas reales con menor costo, no maximizar número de índices.

## 1. Prueba basada en evidencia

Registrar por consulta: identificador, SQL parametrizado, frecuencia, p50/p95/p99 (cuando disponible), filas esperadas/reales, volumen de tabla, filtros/ordenamiento, límite SLA y `EXPLAIN` sanitizado. Medir antes/después con datos representativos. No declarar una mejora por una diferencia casual o entorno irrelevante.

```sql
-- Solo consultas SELECT en entorno seguro; ANALYZE ejecuta la consulta.
EXPLAIN (ANALYZE, BUFFERS, VERBOSE)
SELECT o.id, o.status, o.created_at
FROM app.orders AS o
WHERE o.customer_id = '00000000-0000-0000-0000-000000000001'
ORDER BY o.created_at DESC, o.id DESC
LIMIT 25;
```

Los archivos de ejemplo usan tablas de un esquema didáctico. **Para DML**, evitar `EXPLAIN ANALYZE` en producción: la operación se ejecuta. La transacción con `ROLLBACK` tampoco revierte todos los efectos externos (secuencias, funciones externas, notificaciones, etc.).

## 2. Selección de índices

- **B-tree:** filtros de igualdad/rango, orden y joins típicos. En compuestos, analizar columnas de igualdad, rangos y orden; comprobar el plan, no aplicar una regla ciega.
- **Índice de FK:** las referencias desde tablas hijas pueden requerir índice para joins y mantenimiento de filas padre; no se crea automáticamente.
- **Parciales:** subconjuntos estables y frecuentes, p. ej. `WHERE deleted_at IS NULL`; comprobar que la consulta permite utilizar el predicado.
- **Funcionales:** búsquedas `lower(email)` u otras expresiones repetidas; considerar coste y semántica de normalización.
- **GIN:** casos de `jsonb`, arrays, full-text; comparar con B-tree/extracción a columnas.
- **BRIN:** rangos físicamente correlacionados y tablas grandes; justificar con pruebas.
- **Unique:** crea su propio índice; no duplicar `PRIMARY KEY` ni `UNIQUE` manualmente.
- **Covering / INCLUDE:** útil para casos demostrados, aumenta almacenamiento/escritura; `index-only scan` depende de visibilidad.

**NO recomendado:** crear índices para todos los `*_id`, ordenar nombres por gusto, eliminar índices solo por bajo contador si hay cargas periódicas poco frecuentes. Considerar estadísticas, tamaño, bloqueos y cambios de plan antes de concluir.

## 3. Consultas eficientes

- Usar columnas específicas, evitar `SELECT *` en rutas críticas y consultas N+1 del ORM.
- Mantener filtros y ORDER BY en SQL; analizar índices para ruta de búsqueda real.
- Paginar con desempate único: `ORDER BY created_at DESC, id DESC`; para keyset usar `(created_at, id) < ($cursor_at, $cursor_id)` si ambos valores y dirección coinciden.
- Usar sentencias preparadas o parametrizadas; verificar comportamiento ante distribuciones muy sesgadas y planes genéricos cuando proceda.
- Mantener transacciones cortas; evitar llamadas de red dentro de transacciones abiertas.
- Agrupar escrituras/batches con límites razonables y medir su impacto WAL, autovacuum y replicación.

## 4. Concurrencia y consistencia

| Problema | Control posible | Verificación |
|---|---|---|
| Lost update | versión optimista, `UPDATE ... WHERE version = ?`, `FOR UPDATE` | Dos sesiones en conflicto |
| Duplicados por carrera | `UNIQUE` + `INSERT ... ON CONFLICT` apropiado | Dos inserciones paralelas |
| Operación de saldo | actualización atómica, locks e invariantes | Prueba con múltiples escritores |
| Deadlocks | orden estable de locks, transacciones cortas y retry selectivo | Logs y pruebas paralelas |
| Mensaje duplicado | clave de idempotencia unique + transacción | Reintento del mismo evento |

Elegir `READ COMMITTED`, `REPEATABLE READ` o `SERIALIZABLE` conforme a anomalías concretas; bajo `SERIALIZABLE`, la aplicación debe saber reintentar errores `serialization_failure` sin efectos externos duplicados.

## 5. Mantenimiento y observabilidad

Medir: `pg_stat_statements` si está disponible/configurado, `pg_stat_activity`, `pg_stat_user_tables`, estadísticas de índice, tamaño de tablas, ratios de dead tuples, vacuum/autovacuum, locks, crecimiento WAL, lag de réplica y saturación de conexiones. No usar un único indicador (p. ej., hit rate) como diagnóstico universal.

```sql
-- Diagnóstico orientativo (lectura). Ver permisos y versión.
SELECT schemaname, relname, n_live_tup, n_dead_tup,
       last_autovacuum, last_autoanalyze
FROM pg_stat_user_tables
ORDER BY n_dead_tup DESC
LIMIT 20;
```

Revisar estadísticas tras grandes cambios de datos y después de cargas masivas (`ANALYZE` cuando corresponda). Vigilar transaction ID wraparound, autovacuum y bloqueos prolongados.

## 6. Migraciones sensibles al rendimiento

- `CREATE INDEX CONCURRENTLY`: reduce bloqueo de escrituras, tarda más y no corre dentro de transacción explícita. Puede dejar índices inválidos si falla; revisar `pg_index.indisvalid` y procedimiento de limpieza.
- `ALTER TABLE`: lock y reescritura dependen de operación y versión. Registrar hipótesis, volumen y estrategia por fases.
- Backfills: lotes controlados, posibilidad de pausa/reanudación, métricas, reconciliación e idempotencia.
- Particionado: no asumir que acelera todo; introducirlo solo tras estudiar pruning, claves, índices, retención y operaciones.

## 7. Informe de optimización mínimo

1. Consulta y caso de uso; 2. Plan y métricas **antes**; 3. Alternativas, índice/SQL propuestos; 4. Resultados **después** bajo condiciones comparables; 5. Aumento de escritura/almacenamiento; 6. Riesgos de deploy; 7. Decisión y fecha de reevaluación.
