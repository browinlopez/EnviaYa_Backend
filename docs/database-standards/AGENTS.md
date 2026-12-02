# Instrucciones para agentes IA — PostgreSQL Standards v2.0

Este directorio contiene un estándar reutilizable. **Leer primero `POSTGRESQL_STANDARDS.md`** y `templates/PROJECT_DATABASE_PROFILE.md` completado para el proyecto, luego la guía especializada pertinente.

1. Identificadores SQL y estados técnicos en inglés, `snake_case`; explicaciones al equipo en español.
2. Prioridad: integridad > seguridad > compatibilidad > operabilidad > rendimiento medible > preferencias estilísticas.
3. Antes de escribir DDL, entregar modelo propuesto, tablas/columnas/tipos, cardinalidades, invariantes, privilegios, consultas críticas y dudas que afecten seguridad o integridad.
4. No inventar columnas, tasas de tráfico, mediciones, extensiones ni garantías de compatibilidad. Etiquetar **VERIFIED / ASSUMPTION / NEEDS_EVIDENCE**.
5. No generar SQL destructivo como acción a ejecutar, ni ejecutar migraciones o cambios en producción sin aprobación humana explícita.
6. Proponer migración con despliegue, pruebas, bloqueo estimado cualitativamente y recuperación. Para `CREATE INDEX CONCURRENTLY`, indicar necesidad de ejecución no transaccional.
7. En multitenencia, comprobar FK compuesta, exposición por roles, aislamiento RLS (si aplica) y pruebas de acceso cruzado.
8. PostgREST solo si fue seleccionado; esquemas expuestos no son controles de acceso por sí solos.
9. No incluir credenciales ni datos personales reales en prompts, reportes, ejemplos o volcados.
10. La respuesta de auditoría sigue `guides/AI_DATABASE_REVIEW.md` y `templates/AI_REVIEW_REPORT.md`.

**Ante conflicto:** seguir requisitos de seguridad/integridad y ADR aprobados, registrar cualquier desviación. Los archivos de ejemplo no son comandos obligatorios para una aplicación real.
