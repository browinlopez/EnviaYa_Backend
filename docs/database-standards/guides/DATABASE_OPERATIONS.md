# Database Operations — cambios, despliegue, backups y recuperación

**Depende de:** [norma maestra](../POSTGRESQL_STANDARDS.md). La disponibilidad y recuperación deben basarse en objetivos definidos por el proyecto, no en promesas implícitas.

## 1. Ambientes y control de cambios

- Local/desarrollo, CI efímero, staging y producción deben tener migraciones compatibles y versiones PostgreSQL explícitas.
- Una migración desplegada en un entorno compartido se considera inmutable. Corregir con otra migración, no editar historial.
- El framework (Laravel migrations, Prisma, Flyway, Liquibase, SQL puro, etc.) es dueño del historial de ejecución. **No mezclar dos runners sin estrategia de orquestación**.
- Separar credenciales de migración de las de runtime.
- Registrar autor, ticket, alcance, backup relevante, versión, aprobadores, ventana, verificación posterior y recuperación.

## 2. Orden de despliegue preferido — expand / contract

1. **Expand:** agregar columnas nullable, tablas, índices o contratos compatibles.
2. **Ship compatible code:** escribir ambos formatos o leer versión antigua/nueva cuando sea necesario.
3. **Backfill:** migrar datos en lotes reanudables, idempotentes y observables. Controlar p95, locks, WAL y lag.
4. **Validate:** comprobar conteos, nulidad, integridad y reglas de negocio; añadir validaciones cuando sea seguro.
5. **Switch:** consumidores nuevos pasan a usar nueva estructura; monitorear.
6. **Contract:** eliminar columnas/compatibilidad obsoleta en despliegue posterior tras aprobar irreversible.

Ejemplos de técnicas a evaluar según versión y operación: constraint `NOT VALID` y validación posterior, índices concurrentes, defaults que evitan reescrituras en versiones compatibles, reducir transacciones largas.

## 3. Riesgos y límites de migración

| Cambio | Riesgo | Acción preventiva |
|---|---|---|
| Agregar `NOT NULL` a tabla con datos | Fallo por NULLs, validación y bloqueo | Revisar datos, backfill y plan por fases |
| Cambiar tipo | Reescritura y bloqueo potencial | Prueba representativa y alternativa expand/contract |
| Renombrar columna | Romper versión anterior de API/ORM | Alias/compatibilidad temporal |
| Índice de tabla grande | Escrituras bloqueadas en index normal | Evaluar `CONCURRENTLY` fuera de transacción |
| FK sobre tabla grande | Validación larga/locks | Evaluar `NOT VALID`, luego `VALIDATE CONSTRAINT` |
| Borrado masivo | WAL, bloqueos, retención y lag | Lotes y autorización explícita |
| `DROP ... CASCADE` | Pérdida en cascada | Evitar salvo aprobación extraordinaria |

`lock_timeout` y `statement_timeout` pueden proteger el despliegue, pero deben configurarse contextual y cuidadosamente. No aplicar valores arbitrarios globalmente.

## 4. Pipeline CI recomendado

1. Comprobar sintaxis/formato/nomenclatura y diff de migraciones.
2. Levantar PostgreSQL de versión compatible **en entorno aislado**.
3. Aplicar historial completo desde cero y aplicar nueva migración sobre estado representativo anterior.
4. Ejecutar pruebas de constraints, integridad referencial, datos existentes, transacciones y autorización/RLS.
5. Revisar SQL de reportes/consultas críticas y planes cuando aplique.
6. Generar `MIGRATION_REVIEW`, anexar hallazgos IA como evidencia secundaria, obtener aprobación humana.
7. Probar rollback de código o recuperación restaurando snapshot/backups; el rollback de DDL puede no ser viable.

## 5. Backup, RPO y RTO

- **RPO:** pérdida máxima tolerable de datos (p. ej., 15 minutos), lo define el negocio.
- **RTO:** tiempo máximo tolerable de restauración, medido en simulacros.
- Una política de backups **DEBE** especificar periodicidad, destino separado, cifrado/control de acceso, retención, monitoreo de éxito, pruebas de restauración y responsable.
- `pg_dump` es respaldo lógico; por sí solo no habilita recuperación punto-en-el-tiempo (PITR).
- Para PITR evaluar **base backup + archivado continuo WAL**, y documentar costos, almacenamiento, lag y procedimiento. La mera existencia del archivo WAL local NO equivale a backup externo.
- Probar restauración en infraestructura separada, integridad, privilegios, extensión/versiones y conexión de la aplicación. Registrar RPO/RTO realmente logrados.
- Nunca almacenar backups, claves o datos reales sensibles dentro del repo de estándares.

## 6. Disponibilidad y mantenimiento

Definir métricas/alertas para: CPU y disco/IOPS, espacio libre, conexión/pool saturado, autovacuum, tabla con demasiados dead tuples, consultas p95, deadlocks, replica lag, bloqueos y transacciones antiguas, fallos de backup, crecimiento WAL y errores de migración. Establecer responsables y umbrales según línea base.

Antes de cambios mayores de versión: revisar notas de compatibilidad, extensiones, consultas afectadas, collation, índices, espacio, posible necesidad de `REINDEX`, plan de ensayo y capacidad de restauración. Evitar configurar valores genéricos de `shared_buffers`, `work_mem` o `max_connections` sin conocer recursos/volumen.

## 7. Runbook de despliegue

**Preflight:** ticket y aprobador; versión; backups recientes verificables; espacio/replica; dependencias; bloqueos potenciales; SQL revisado; plan de paro.

**Durante:** registrar inicio y migración; aplicar con runner oficial; observar conexiones, locks, lag y errores; no improvisar DDL en producción.

**Postflight:** comparar esquemas, contar filas/validar invariantes, smoke tests de app y permisos, monitoreo de latencia, actualizar documentación.

**Falla:** parar la automatización, evaluar reversión de aplicación o restauración; no asumir que `DOWN` reparará datos; realizar investigación y registrar incidente.

## 8. Checklist operativo

- [ ] Existe respaldo *restaurable* y dueño del proceso.
- [ ] RPO/RTO definidos o marcados pendientes.
- [ ] Riesgo de locking y compatibilidad revisados.
- [ ] Backfill idempotente con validación, si aplica.
- [ ] Pruebas de migración realizadas en entorno efímero.
- [ ] Credenciales separadas; monitoreo disponible.
- [ ] Estrategia de pausa, recuperación y comunicación aprobada.
