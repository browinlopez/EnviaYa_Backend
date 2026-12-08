# PostgreSQL Engineering Standards — v2.0

**Idioma de trabajo:** español para explicaciones; **inglés obligatorio** para identificadores SQL, objetos y estados internos.  
**Versión:** 2.0 · **Fecha:** 2026-11-10 · **Compatibilidad de ejemplos:** PostgreSQL 15+; confirmar versión exacta del proyecto.  
**Aplicación:** PostgreSQL; PostgREST es opcional y se rige además por su propia guía.

> Este paquete es un estándar de ingeniería, **no** una base de datos que deba ejecutarse automáticamente. Los archivos `examples/` son ejemplos aislados de aprendizaje y pruebas, no migraciones obligatorias de una aplicación.

## Inicio rápido — 5 pasos

1. Copiar la carpeta `postgresql-standards-v2.0/` a `docs/database-standards/` del repositorio, o mantenerla como repositorio de estándares compartidos.
2. Leer [POSTGRESQL_STANDARDS.md](POSTGRESQL_STANDARDS.md), que contiene las reglas **MUST / SHOULD / MAY**.
3. Completar [templates/PROJECT_DATABASE_PROFILE.md](templates/PROJECT_DATABASE_PROFILE.md) **antes** del primer DDL; sin perfil, la IA debe declarar supuestos y pedir evidencia cuando sea imprescindible.
4. Usar las guías y plantillas pertinentes. Para una tabla nueva: `DATABASE_DESIGN` + `ENTITY_SPEC` + `MIGRATION_REVIEW`; para producción, añadir rendimiento, seguridad y operaciones.
5. Pedir a la IA una revisión con [guides/AI_DATABASE_REVIEW.md](guides/AI_DATABASE_REVIEW.md) y [templates/AI_REVIEW_REPORT.md](templates/AI_REVIEW_REPORT.md); aprobar y probar antes de aplicar.

## Mapa del paquete

| Archivo | Para qué sirve |
|---|---|
| [POSTGRESQL_STANDARDS.md](POSTGRESQL_STANDARDS.md) | Fuente normativa: convenciones, límites y aceptación |
| [AGENTS.md](AGENTS.md) | Instrucciones compactas que puede leer un agente de codificación |
| [guides/DATABASE_DESIGN.md](guides/DATABASE_DESIGN.md) | Requisitos, ERD, normalización, entidades y modelado |
| [guides/DATABASE_PERFORMANCE.md](guides/DATABASE_PERFORMANCE.md) | Índices, EXPLAIN, concurrencia, SQL y monitoreo |
| [guides/DATABASE_SECURITY.md](guides/DATABASE_SECURITY.md) | Privilegios, RLS, aislamiento, secretos y privacidad |
| [guides/DATABASE_OPERATIONS.md](guides/DATABASE_OPERATIONS.md) | Migraciones, CI, despliegue, respaldo y recuperación |
| [guides/POSTGREST_GUIDELINES.md](guides/POSTGREST_GUIDELINES.md) | Contratos REST, roles, vistas y exposición por API |
| [guides/AI_DATABASE_REVIEW.md](guides/AI_DATABASE_REVIEW.md) | Contrato de revisión, evidencia, severidades y prompts |
| [templates/](templates/) | Perfil de proyecto, ficha de entidad, ADR y revisiones |
| [examples/](examples/README.md) | SQL didáctico para probar en BD desechable |
| [references/OFFICIAL_REFERENCES.md](references/OFFICIAL_REFERENCES.md) | Enlaces a documentación oficial y dependencias de versión |
| [scripts/validate_package.py](scripts/validate_package.py) | Revisión local de estructura y enlaces sin conexión a BD |

## Jerarquía de reglas

1. Requisitos de seguridad, integridad, privacidad y necesidades regulatorias del proyecto.
2. `POSTGRESQL_STANDARDS.md` (norma general).
3. Guías especializadas para decisiones que dependan del contexto.
4. ADR aprobados del proyecto para excepciones puntuales y justificadas.
5. Ejemplos (orientativos, nunca más importantes que el modelo real).

No se debe forzar una arquitectura compleja. Las decisiones de particionado, RLS, JSONB, audit logging, cache o índices especiales requieren un caso de uso.

## Integración con IA

Prompt inicial sugerido:

```text
Actúa como arquitecto sénior PostgreSQL. Lee primero
POSTGRESQL_STANDARDS.md, luego el perfil del proyecto y las guías aplicables.
Diseña y revisa cambios según el contrato de guides/AI_DATABASE_REVIEW.md.
No inventes requisitos, estadísticas, versiones ni pruebas ejecutadas.
Distingue HECHOS, SUPUESTOS y PENDIENTES.
No apliques SQL ni migraciones; entrega propuestas revisables, pruebas y plan de recuperación.
``` 

**IA y automatización:** el análisis con IA complementa la revisión de un desarrollador/DBA; no la reemplaza.

## Comprobación del paquete

```bash
python scripts/validate_package.py
```

El script revisa archivos obligatorios, enlaces relativos y nombres de ejemplo de migraciones. **No** valida rendimiento SQL ni ejecuta código en PostgreSQL.

## Licencia interna de uso y mantenimiento

Plantilla reutilizable sin dependencia de framework: Laravel, Django, Node.js, NestJS, etc. Cada proyecto debe registrar en su `PROJECT_DATABASE_PROFILE.md` su herramienta de migraciones, versión PostgreSQL, infraestructura y reglas de negocio. Actualizar versiones y ADR de acuerdo con las decisiones del equipo.
