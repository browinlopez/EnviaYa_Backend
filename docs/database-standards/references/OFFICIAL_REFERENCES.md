# Referencias oficiales y compatibilidad

Consultadas al preparar la v2.0 (2026-11-10). Los enlaces `/current/` cambian cuando PostgreSQL publica versiones nuevas. **Verificar siempre la versión exacta instalada**; ejemplos del paquete orientados a PostgreSQL 15+.

## PostgreSQL

- [Constraints — PK, FK, CHECK, UNIQUE](https://www.postgresql.org/docs/current/ddl-constraints.html)
- [Data types](https://www.postgresql.org/docs/current/datatype.html)
- [CREATE TABLE](https://www.postgresql.org/docs/current/sql-createtable.html)
- [Row-level security](https://www.postgresql.org/docs/current/ddl-rowsecurity.html)
- [GRANT](https://www.postgresql.org/docs/current/sql-grant.html)
- [CREATE VIEW / security_invoker](https://www.postgresql.org/docs/current/sql-createview.html)
- [Indexes](https://www.postgresql.org/docs/current/indexes.html)
- [CREATE INDEX / CONCURRENTLY](https://www.postgresql.org/docs/current/sql-createindex.html)
- [EXPLAIN](https://www.postgresql.org/docs/current/using-explain.html)
- [ALTER TABLE](https://www.postgresql.org/docs/current/sql-altertable.html)
- [Transaction isolation](https://www.postgresql.org/docs/current/transaction-iso.html)
- [Monitoring stats](https://www.postgresql.org/docs/current/monitoring-stats.html)
- [Backup and restore](https://www.postgresql.org/docs/current/backup.html)
- [WAL archive / PITR](https://www.postgresql.org/docs/current/continuous-archiving.html)
- [Security definer functions](https://www.postgresql.org/docs/current/sql-createfunction.html)

## PostgREST (opcional)

- [Schemas to expose](https://docs.postgrest.org/en/stable/references/api/schemas.html)
- [Authentication and DB roles](https://docs.postgrest.org/en/stable/references/auth.html)
- [Configuration](https://docs.postgrest.org/en/stable/references/configuration.html)

## Observaciones sobre versiones

- PostgreSQL 15 introdujo la opción de vista `security_invoker`; usar una alternativa y revisión específica para versiones más antiguas.
- `CREATE INDEX CONCURRENTLY` no corre dentro de transacciones explícitas y requiere procedimiento especial en migradores transaccionales.
- Funciones, índices, RLS, `NULLS NOT DISTINCT`, opciones de particionado y procedimientos de backup varían por versión; validar en el manual correspondiente.
- Este estándar **no presupone** que `pg_stat_statements`, extensiones o una arquitectura de réplica estén instaladas.
