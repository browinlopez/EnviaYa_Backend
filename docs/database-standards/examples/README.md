# Ejemplos SQL — NO desplegar automáticamente

Los ejemplos usan PostgreSQL **15+**, UUID, `app.tenants`, `app.customers` y `app.orders` con FKs conscientes de tenant. Están pensados **exclusivamente para una base de datos de laboratorio desechable**.

⚠️ **No son una configuración segura de producción**: no incluyen roles ni políticas RLS, ni reglas de autenticación; el simple `tenant_id` no garantiza aislamiento de lectura/escritura. Incorporar la guía de seguridad y los requisitos del proyecto antes de utilizar diseños similares en una aplicación real.

## Aplicación manual en un entorno de prueba

```bash
# Elegir una BD desechable, no usar credenciales de producción.
psql -X -v ON_ERROR_STOP=1 -d "$TEST_DATABASE_URL" \
  -f examples/migrations/20261110_001_create_example_core.sql
psql -X -v ON_ERROR_STOP=1 -d "$TEST_DATABASE_URL" \
  -f examples/migrations/20261110_002_create_example_orders.sql
psql -X -v ON_ERROR_STOP=1 -d "$TEST_DATABASE_URL" \
  -f examples/tests/INTEGRITY_TESTS.sql
```

**Importante:** los archivos son independientes y NO constituyen un historial de migración administrado. En aplicaciones reales, usar la herramienta de migración oficial del framework y no repetir estos archivos literalmente.

`queries/EXPLAIN_EXAMPLE.sql` incluye un SQL de consulta para explicar planes, pero necesita datos de prueba y la estructura anterior. No demuestra rendimiento por sí mismo.
