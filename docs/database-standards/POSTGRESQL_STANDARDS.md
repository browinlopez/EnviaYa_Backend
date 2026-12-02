# PostgreSQL Standards — Norma maestra v2.0

**Versión:** 2.0  
**Fecha:** 2026-11-10  
**Ámbito:** diseño, implementación, evolución y operación de PostgreSQL. PostgREST, cuando corresponda.  
**Objetivo:** consistencia, integridad, seguridad, mantenibilidad, rendimiento medible y revisiones efectivas con IA.

## 0. Lenguaje normativo y alcance

- **MUST / DEBE:** obligatorio salvo excepción aprobada y registrada en un ADR.
- **SHOULD / DEBERÍA:** preferido; desviación con justificación corta documentada.
- **MAY / PUEDE:** opción contextual.
- Ninguna regla obliga a crear tablas, triggers, índices, esquemas, RLS o servicios innecesarios.
- El equipo registra en `templates/PROJECT_DATABASE_PROFILE.md` versión, extensión/ORM, aislamiento, disponibilidad y restricciones. Los ejemplos apuntan a PostgreSQL **15+**; documentar compatibilidad antes de copiar SQL.

## 1. Principios

1. **Integrity first:** invariantes críticas en `PRIMARY KEY`, `FOREIGN KEY`, `NOT NULL`, `UNIQUE`, `CHECK`, transacciones; no solo en aplicación.
2. **Schema as code:** estructuras versionadas en migraciones; prohibidos cambios manuales permanentes sin migración y trazabilidad.
3. **Least privilege:** usuarios de aplicación sin superusuario, privilegios mínimos, control de exposición.
4. **Workload-driven performance:** optimizar consultas observables, no inventar cuellos de botella.
5. **Explicit ownership:** una fuente de verdad y dueño de cada dato; explicar derivaciones.
6. **Safe evolution:** expand/contract, revisión de locks, datos existentes y estrategia de recuperación.
7. **Simple by default:** empezar por 3NF razonable y modelo de consultas; particiones/triggers/JSONB solo si se justifican.
8. **Evidence in AI reviews:** cada hallazgo debe indicar evidencia o requerir medición; nunca afirmar pruebas que no se corrieron.

## 2. Idioma y nomenclatura

**DEBE:** usar inglés técnico en esquemas, tablas, columnas, índices, constraints, vistas, funciones, enums/estados, migraciones y aliases SQL versionados. Documentación funcional y mensajes de interfaz pueden estar en español.

**DEBE:** usar minúsculas `snake_case`, ASCII, sin identificadores entre comillas para mantener mayúsculas; evitar palabras reservadas, abreviaturas oscuras y nombres ambiguos. Limitar identificadores a 63 **bytes** (valor estándar); validar si se modifica `NAMEDATALEN`.

| Objeto | Convención | Ejemplo |
|---|---|---|
| Tabla | plural | `customers`, `order_items` |
| PK columna | `id` en entidades | `id` |
| FK columna | entidad singular + `_id` | `customer_id` |
| PK constraint | `pk_<table>` | `pk_customers` |
| FK constraint | `fk_<table>_<column>` | `fk_orders_customer_id` |
| Unique constraint | `uq_<table>_<columns>` | `uq_customers_email` |
| Check constraint | `ck_<table>_<rule>` | `ck_orders_total_nonnegative` |
| Índice | `idx_<table>_<key>` | `idx_orders_customer_id_created_at` |
| Índice único especial | `uidx_<table>_<key>` | `uidx_users_email_lower` |
| Trigger | `trg_<table>_<reason>` | `trg_orders_updated_at` |
| Función | verbo + objeto | `calculate_order_total` |
| Booleano | `is_`, `has_`, `can_` | `is_active` |
| Instante | sufijo `_at` | `paid_at` |
| Fecha civil | sufijo `_date` | `birth_date` |
| Cantidad con unidad | unidad explícita | `weight_kg` |
| Migración SQL | `YYYYMMDD_NNN_action_object.sql` | `20261110_001_create_customers.sql` |

Tablas puente: nombres consistentes que no colisionen con entidades; ejemplo `product_categories`, con PK compuesta o unique explícita. **SHOULD:** respetar convenciones nativas del framework si obligatorias; documentar divergencia.

## 3. Esquemas y límites arquitectónicos

- **MAY:** `public` para proyectos pequeños totalmente controlados, sin asumir exposición pública.
- **SHOULD:** `app` para datos de negocio, `api` solo para objetos deliberadamente expuestos por PostgREST, `audit` cuando exista trazabilidad requerida. No crear esquemas por cada tabla o módulo trivial.
- **DEBE:** referenciar `schema.table` en migraciones y SQL administrativo, usar `search_path` controlado en funciones sensibles, no conceder `CREATE` indiscriminadamente a roles no confiables.
- **DEBE:** separar rol propietario/migración del rol de aplicación y del rol PostgREST (si existe).

## 4. Tipos de datos y reglas

| Necesidad | Preferencia | Precaución |
|---|---|---|
| Identificador global | `uuid DEFAULT gen_random_uuid()` | Elegir estrategia por dominio, costo de índice y exposición |
| Identificador interno secuencial | `bigint GENERATED ... AS IDENTITY` | Alternativa válida; no usar `serial` por inercia en nuevos diseños |
| Texto | `text` | `varchar(n)` solo si límite es regla de negocio |
| Contadores | `integer`, `bigint` | Ajustar rango; evitar negativos con `CHECK` si aplica |
| Dinero exacto | `numeric(p,s)` + moneda | Política de redondeo y escalas por moneda; evitar `float` |
| Instantes | `timestamptz` | Normalizar representación, conversiones al presentar |
| Fechas civiles | `date` | No tratarlas como timestamps |
| Horas de agenda | `time` (+ zona/contexto si corresponde) | No representan un instante universal |
| Booleanos | `boolean` | `NOT NULL` y default solo cuando dominio lo exige |
| Semiestructurado | `jsonb` | No sustituir relaciones ni validaciones indispensables |
| IP | `inet` | Para comparaciones semánticas |

- **DEBE:** modelar `NULL` como ausencia de dato cuando es válida; no usar `''`, `0` o fechas ficticias para ocultar desconocimiento.
- **DEBE:** definir restricciones sobre precios, cantidades, intervalos y unicidad según negocio, no usar reglas arbitrarias.
- **SHOULD:** `created_at timestamptz NOT NULL DEFAULT now()` en tablas transaccionales relevantes. `updated_at` solo si backend/trigger lo mantiene **en actualizaciones**, no solo con `DEFAULT`.
- **MAY:** `deleted_at` por políticas de archivado/borrado lógico; no por defecto universal. Definir implicación en unicidad e índices.
- **SHOULD:** estados acotados mediante `CHECK`, tabla catálogo o enum según estabilidad/cambio requerido; evitar valores internos traducidos.

## 5. Diseño y modelo relacional

- **DEBE:** describir propósito, ciclo de vida, PK, cardinalidad, ownership, relaciones y reglas de negocio antes de crear migración.
- **SHOULD:** buscar diseño cercano a 3NF; desnormalización exige evidencia, dueño del dato, sincronización y control de inconsistencias.
- **DEBE:** implementar claves foráneas verdaderas; poner `ON DELETE RESTRICT/NO ACTION/CASCADE/SET NULL` solo tras decidir efecto de eliminación y retención.
- **DEBE:** tener restricciones reales para prevenir duplicados. `UNIQUE` permite comportamientos particulares con `NULL`; validar semántica requerida y versión (p. ej., `NULLS NOT DISTINCT` en versiones compatibles).
- **SHOULD:** indexar FKs del lado referenciante cuando lecturas, joins o mantenimiento de la tabla padre lo requieran; PostgreSQL no crea esos índices automáticamente.
- **MUST en multitenencia compartida:** prevenir referencias cruzadas mediante el modelo y las autorizaciones; considerar FKs compuestas `(tenant_id, entity_id)`, RLS y pruebas de acceso, no solamente filtro frontend.

Consultar [DATABASE_DESIGN](guides/DATABASE_DESIGN.md).

## 6. Consultas, índices y concurrencia

- **DEBE:** justificar cada índice con consulta crítica, cardinalidad y costo de escritura. PK y UNIQUE ya crean índices: no duplicarlos.
- **DEBE:** probar cambios de rendimiento con datos representativos y `EXPLAIN (ANALYZE, BUFFERS)` cuando sea seguro; `ANALYZE` ejecuta la consulta.
- **SHOULD:** usar orden estable y paginación keyset para listados profundos; índice alineado con `WHERE` y `ORDER BY` reales.
- **DEBE:** incluir transacciones para operaciones atómicas; seleccionar nivel de aislamiento y estrategia de bloqueo/idempotencia conforme a la anomalía concreta.
- **SHOULD:** establecer timeouts de aplicación y medir bloqueos y transacciones largas.
- **NO DEBE:** crear índices parciales, GIN, BRIN, particiones o materialized views sin evidencia de uso.

Consultar [DATABASE_PERFORMANCE](guides/DATABASE_PERFORMANCE.md).

## 7. Seguridad y privacidad

- **MUST:** roles separados, permisos mínimos, credenciales fuera del código, conexiones seguras y consultas parametrizadas.
- **MUST:** probar acceso real con rol de la aplicación, incluido bloqueo de operaciones no autorizadas.
- **MUST en multitenencia:** probar lectura, escritura, relaciones y funciones cruzadas entre tenants.
- **SHOULD:** RLS si actores acceden directamente/semidirectamente a DB o mediante PostgREST; no asumir que RLS sustituye `GRANT`.
- **DEBE:** revisar propietarios de vistas, funciones `SECURITY DEFINER`, `search_path`, y acceso por `public` o funciones `EXECUTE`.
- **MUST:** no entregar datos productivos sensibles a asistentes IA, commits o tickets. Enmascarar ejemplos y planes.
- **DEBE:** documentar retención, clasificación de datos y solicitudes de borrado o anonimización cuando el negocio lo requiera.

Consultar [DATABASE_SECURITY](guides/DATABASE_SECURITY.md).

## 8. Migraciones y despliegue

- **MUST:** cada cambio en migración rastreable, revisable y aplicado mediante la herramienta del proyecto; migraciones compartidas aplicadas son inmutables.
- **MUST:** evaluar compatibilidad con código en ejecución, datos preexistentes, locks, tiempo de despliegue y plan de recuperación.
- **SHOULD:** expand → backfill controlado → validar → cambiar consumidores → contract en cambios incompatibles.
- **MUST:** no ejecutar operaciones destructivas, masivas o irreversibles sin autorización humana, backup comprobado y plan de reversión/recuperación.
- **DEBE:** tener pruebas de integridad, migración en BD efímera, regresión y seguridad antes de producción.
- **RECORDATORIO:** `CREATE INDEX CONCURRENTLY` no se ejecuta dentro de un bloque transaccional explícito; el gestor de migraciones debe soportarlo.

Consultar [DATABASE_OPERATIONS](guides/DATABASE_OPERATIONS.md).

## 9. PostgREST (solo si se adopta)

- **MUST:** separar objetos internos y contrato API; decidir esquemas expuestos explícitamente.
- **MUST:** controlar roles, claims JWT, permisos y políticas por objeto; los esquemas por sí solos no garantizan autorización.
- **MUST:** verificar comportamiento de vistas (`security_invoker` disponible desde PostgreSQL 15), funciones y RLS con el rol efectivo.
- **SHOULD:** versionar la API y planear compatibilidad con apps móviles u otros clientes distribuidos.

Consultar [POSTGREST_GUIDELINES](guides/POSTGREST_GUIDELINES.md).

## 10. Documentación exigible por cambio

Para tablas importantes: [ENTITY_SPEC](templates/ENTITY_SPEC.md). Para decisiones no evidentes: [ADR](templates/ADR.md). Para todo cambio de esquema: [MIGRATION_REVIEW](templates/MIGRATION_REVIEW.md). La propuesta IA usa [AI_REVIEW_REPORT](templates/AI_REVIEW_REPORT.md).

**Mínimos:** motivación, DDL propuesto, restricciones, consultas críticas, roles/RLS, riesgos, pruebas, despliegue y recuperación.

## 11. Definition of Done

- [ ] Requisitos y decisión de modelo documentados; preguntas abiertas identificadas.
- [ ] Identificadores en inglés, `snake_case`; nombres y tipos consistentes.
- [ ] PK/FK/UNIQUE/CHECK/NULL y delete rules correctos, con pruebas positivas y negativas.
- [ ] Índices y consultas críticas justificadas por evidencia o marcadas como pendientes de medición.
- [ ] Roles, acceso transversal y RLS verificados si aplica; sin datos secretos en archivos.
- [ ] Migración repetible en entorno de pruebas, con estrategia de deploy y recuperación.
- [ ] Documentos/ADR actualizados, revisión humana aprobada.

## 12. Política de IA

**DEBE:** separar *VERIFIED* (observado), *ASSUMPTION* y *NEEDS_EVIDENCE*. No afirmar que una consulta es más rápida, segura o compatible sin pruebas. No crear recursos ni ejecutar SQL automáticamente. Utilizar [AI_DATABASE_REVIEW](guides/AI_DATABASE_REVIEW.md) y su formato de hallazgos.

## 13. Excepciones

Cualquier incumplimiento de MUST/DEBE requiere ADR que documente **motivo, alternativas, impacto, riesgos, aprobador, fecha de revisión y forma de validación**. Una excepción no se convierte en regla universal.

## 14. Fuentes

Véase [OFFICIAL_REFERENCES](references/OFFICIAL_REFERENCES.md). Verificar comportamiento contra la versión instalada; la documentación `current` evoluciona con PostgreSQL.
