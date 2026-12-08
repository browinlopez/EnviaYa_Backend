# AI Database Review — contrato obligatorio de revisión

**Depende de:** [norma maestra](../POSTGRESQL_STANDARDS.md). El asistente ofrece análisis y propuestas; jamás afirma haber ejecutado acciones no observadas.

## 1. Insumos mínimos

- Contexto: objetivo, versión PostgreSQL, ORM/runner y ambientes.
- DDL/migraciones existentes relevantes, nuevas propuestas y diff.
- Reglas de negocio (incluyendo unicidad, retención y transiciones de estado).
- Cardinalidad, consultas críticas, datos de volumen o la indicación de que se desconocen.
- Topología de acceso: backend, PostgREST, roles, multitenencia, RLS.
- Disponibilidad, objetivos de backup, restricciones de despliegue.

Si faltan datos, no inventar. Una propuesta preliminar puede ser razonable con supuestos etiquetados; hallazgos que dependen de datos inexistentes quedan `NEEDS_EVIDENCE`.

## 2. Prompt de diseño de una BD nueva

```text
Actúa como senior PostgreSQL database architect.
Lee POSTGRESQL_STANDARDS.md, templates/PROJECT_DATABASE_PROFILE.md
(completado) y guides/DATABASE_DESIGN.md; usa guías adicionales si aplica.

Objetivo: convertir estos requerimientos en un modelo relacional seguro y simple.
No inventes reglas; etiqueta VERIFIED, ASSUMPTION, NEEDS_EVIDENCE.
Antes de escribir migraciones, entrega:
1. Glosario funcional y límites del dominio.
2. Entidades, relaciones/cardinalidades y ERD Mermaid.
3. Tabla con columnas, tipos, nullabilidad, defaults y restricciones.
4. Reglas de integridad, unicidad, borrado y retención.
5. Matriz de roles, acceso y aislamiento multitenant si aplica.
6. Consultas críticas e índices candidatos con fundamento.
7. Decisiones ADR, riesgos y preguntas de alto impacto.
8. Migraciones propuestas y pruebas positivas/negativas.
No ejecutes SQL ni afirmes validación empírica no realizada.
```

## 3. Prompt de auditoría de BD existente

```text
Actúa como senior PostgreSQL reviewer y auditor de seguridad.
Sigue POSTGRESQL_STANDARDS.md y guides/AI_DATABASE_REVIEW.md.
Analiza esquema/migraciones/consultas del contexto sin asumir objetos inexistentes.
Busca problemas de integridad, FK, nullabilidad, unicidad, normalización,
seguridad/RLS, exposición PostgREST, desempeño, locks y migraciones.
Para cada hallazgo registra: severidad, objeto, evidencia, impacto,
corrección mínima, prueba de validación y riesgo de despliegue.

Reglas:
- VERIFIED: sustentado por SQL o resultados adjuntos, no por una suposición.
- ASSUMPTION: interpretación que requiere confirmación.
- NEEDS_EVIDENCE: falta dato, plan o prueba.
- No declarar que un índice mejora latencia sin medidas antes/después.
- No generar ni ejecutar acciones destructivas automáticamente.
- Citar versiones PostgreSQL cuando una solución dependa de ellas.
- Priorizar acciones seguras y medir costo de compatibilidad.

Entregar:
A. Resumen ejecutivo (hasta 8 líneas).
B. Tabla de hallazgos (CRITICAL/HIGH/MEDIUM/LOW, evidencia y acción).
C. Diff o SQL propuesto NO ejecutado (en código; con advertencias).
D. Pruebas para comprobar el cambio.
E. Despliegue/rollback o recuperación.
F. Preguntas y supuestos abiertos.
G. Checklist PASS/FAIL/NEEDS_EVIDENCE.
```

## 4. Severidades

| Nivel | Definición | Ejemplo |
|---|---|---|
| CRITICAL | Riesgo inmediato de fuga masiva o pérdida/corrupción importante | Rol público puede leer PII de todos los tenants |
| HIGH | Integridad/seguridad comprometible o indisponibilidad significativa | FK incompleta permite relaciones cruzadas; DROP sin plan |
| MEDIUM | Diseño débil o fallo probable bajo carga/escala prevista | Índice faltante en consulta frecuente demostrada |
| LOW | Convención o mantenimiento no bloqueante | Nombre ambiguo sin impacto funcional |

La severidad debe reflejar contexto, exposición y probabilidad; no asignar CRITICAL a hallazgos estilísticos.

## 5. Contrato de evidencias

Cada hallazgo incluye origen: archivo + línea/objeto SQL, prueba provista, consulta crítica o plan EXPLAIN. Diferenciar **observación de SQL estático** y **resultado de ejecución real**. Si el agente no puede acceder a la BD, declararlo y proponer comandos seguros para que el equipo ejecute.

## 6. Guardrails operativos

- No ejecutar `DROP`, `TRUNCATE`, backfills, migraciones ni cambios en permisos en producción por iniciativa propia.
- No solicitar ni almacenar passwords, tokens o dumps reales en prompts.
- No afirmar backups validados sin prueba de restauración.
- No proponer un patrón RLS como seguro sin conocer autenticación, rol efectivo y vector de manipulación de tenant.
- No añadir índices o campos de auditoría universalmente por estilo.
- Si dos requisitos se contradicen, indicar conflicto y alternativas; no resolver silenciosamente.

## 7. Plantilla de resultado

Utilizar [AI_REVIEW_REPORT](../templates/AI_REVIEW_REPORT.md) y asociar [MIGRATION_REVIEW](../templates/MIGRATION_REVIEW.md) cuando existan migraciones.
