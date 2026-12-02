# Database Design — análisis y modelado

**Depende de:** [norma maestra](../POSTGRESQL_STANDARDS.md). Aplica antes de cualquier primera migración o cambio de modelo.

## 1. Secuencia de diseño

1. **Dominio:** identificar actores, permisos, casos de uso, reglas de negocio, invariantes, datos obligatorios y leyes/políticas aplicables.
2. **Carga de trabajo:** escribir consultas esperadas (filtros, joins, orden), crecimiento aproximado, retención, reportes, frecuencia de escritura; distinguir estimaciones de mediciones.
3. **Modelo conceptual:** entidades, atributos, identidad, propietarios de información; detectar sinónimos y términos ambiguos.
4. **Modelo lógico:** relaciones 1:1, 1:N, N:M, opcionalidad, PK, FK, claves candidatas, unicidad condicionada, dependencias funcionales.
5. **Modelo físico:** tipos, nullabilidad, defaults, checks, acciones de borrado/actualización, índices candidatos, schemas; aplicar nomenclatura.
6. **Revisión por escenarios:** inserciones válidas/inválidas, duplicados, huérfanos, eliminación, edición concurrente, tenant cruzado y consultas críticas.
7. **Documentación y ADR:** `ENTITY_SPEC` por entidad importante y ADR para decisiones con alternativas relevantes.

## 2. Matriz de descubrimiento

| Pregunta | Artefacto esperado |
|---|---|
| ¿Qué proceso representa la entidad? | Propósito y ciclo de vida |
| ¿Cómo se identifica sin ambigüedad? | PK y claves naturales |
| ¿Quién crea/modifica/lee/elimina? | Matriz de permisos |
| ¿Qué valores son imposibles? | `CHECK`, `NOT NULL`, FK, UNIQUE |
| ¿Qué ocurre al eliminar un padre? | Acción `ON DELETE` documentada |
| ¿El dato es calculado o almacenado? | Fuente de verdad y mantenimiento |
| ¿Se necesita historial legal? | Eventos/snapshots/borrado prohibido |
| ¿Quién puede ver datos de otro tenant? | Política explícita de aislamiento |
| ¿Qué consultas son críticas? | Ejemplos SQL y orden/filtros |
| ¿Qué escala/retención se espera? | Estimación con fecha y fuente |

## 3. Cardinalidad y decisiones SQL

- **1:N:** FK del hijo al padre; FK obligatoria si la asociación es obligatoria. Indexar FK según carga.
- **N:M:** tabla puente con FKs reales; unicidad de pareja para evitar duplicidad. Los atributos de la relación pertenecen a esa tabla.
- **1:1:** FK + `UNIQUE` (o PK/FK compartida), y `NOT NULL` cuando corresponda; comprobar si separar tablas tiene propósito.
- **Herencia/polimorfismo:** evitar FK genérica `entity_type`/`entity_id` sin integridad; preferir tablas específicas o arquitectura con control de integridad explícito.
- **Datos históricos:** no sobrescribir hechos que deban ser inmutables; pensar en ledger, movimientos, snapshots y retención.

## 4. Normalización y excepciones

Preferir estructuras cercanas a **tercera forma normal** para atributos funcionalmente dependientes de su clave. Evitar: listas de IDs en `text`, columnas numeradas (`phone_1`, `phone_2`) para colecciones abiertas, JSONB para FKs esenciales, montos calculados replicados en múltiples tablas sin sincronización.

Desnormalizar es aceptable si la lectura/analítica lo necesita y existe evidencia. Documentar (a) origen canónico, (b) cuándo se actualiza copia, (c) reconciliación, (d) prueba de consistencia, (e) plan de retirada. Evitar introducir triggers complejos sin considerar concurrencia.

## 5. Identificadores, unicidad y temporalidad

- Usar `uuid` para IDs opacos/distribuidos cuando aporta valor, o `bigint GENERATED ... AS IDENTITY` para secuencias internas. Registrar elección por proyecto.
- Las claves naturales se protegen con `UNIQUE` si deben permanecer únicas; no usarlas necesariamente como PK si cambian.
- Decidir sensibilidad a mayúsculas de emails/códigos; `UNIQUE(email)` no equivale a unicidad case-insensitive. Evaluar índice único funcional y regla de normalización, sin asumir que `lower()` cubre todas las equivalencias lingüísticas.
- Distinguir `timestamptz` (instante), `date` (día civil), `time` (hora sin fecha). Guardar timezone de usuario si la regla lo exige.
- Timestamps automáticos: `DEFAULT now()` solo en inserción. Si `updated_at` se mantiene por trigger, documentar efecto en actualizaciones vacías, réplicas y scripts.

## 6. Multitenencia — matriz de alternativas

| Estrategia | Ventaja | Riesgo/Coste | Cuándo evaluar |
|---|---|---|---|
| BD separada por tenant | Aislamiento operativo fuerte | Infra/operación por tenant | Requisitos estrictos por cliente |
| Schema por tenant | Aislamiento lógico de namespaces | Migraciones/connection pools complejos | Pocos tenants con personalización |
| Tablas compartidas + `tenant_id` | Costo y evolución simples | Filtración si modelo/permisos fallan | Muchos tenants de tamaño mediano/pequeño |

Si se comparte tabla, cada tabla dependiente debe decidir pertenencia al tenant, y las FKs **deben evitar relaciones cruzadas** cuando el negocio lo prohíbe. Un patrón robusto de integridad es `UNIQUE (tenant_id, id)` en la tabla padre y FK `(tenant_id, parent_id)` en el hijo. Aun así se necesitan autorización y pruebas: la FK no restringe por sí sola lo que el usuario puede leer o modificar.

## 7. Ejemplo ERD conceptual

```mermaid
erDiagram
    TENANTS ||--o{ CUSTOMERS : owns
    TENANTS ||--o{ ORDERS : owns
    CUSTOMERS ||--o{ ORDERS : places
    ORDERS ||--|{ ORDER_ITEMS : contains
    PRODUCTS ||--o{ ORDER_ITEMS : referenced_by
```

El ejemplo no afirma que toda orden deba contener inmediatamente ítems: ese invariante requiere diseño específico (transacción de creación, estado draft o validación diferida). Cada ERD del proyecto debe reflejar reglas reales.

## 8. Antipatrones y validación

- Nombres mixtos (`usuarios`, `orderID`) → unificar inglés + `snake_case`.
- `user_id uuid` sin `FOREIGN KEY` → modelar integridad o justificar relación externa.
- `ON DELETE CASCADE` en facturación → analizar obligación de retención.
- Índice por cada columna → medir patrón y costo de escritura.
- `status` libre sin reglas → definir conjunto válido y transiciones en aplicación/transacciones.
- `deleted_at` sin modificar unicidad/consultas → revisar registros lógicamente activos.
- Relación multitenant con FK solo `customer_id` → comprobar integridad con `tenant_id` compuesto.

## 9. Entrega de diseño antes de SQL

El documento de cambio debe incluir: mapa ER, fichas de entidades, reglas/invariantes, lista de índices candidatos con consulta, matriz de permisos, escenario migratorio y pruebas negativas. Si faltan requisitos críticos, marcarlos `NEEDS_EVIDENCE`; no resolver arbitrariamente.
