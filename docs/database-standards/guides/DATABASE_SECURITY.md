# Database Security — control de acceso, RLS y privacidad

**Depende de:** [norma maestra](../POSTGRESQL_STANDARDS.md). Se asume entorno de desarrollo confiable y revisión independiente antes de producción.

## 1. Modelo de amenazas y límites

Definir quién se conecta a PostgreSQL: backend con credencial compartida, PostgREST, administrador, jobs, BI, terceros. Distinguir **autenticación** (identidad) de **autorización** (qué puede hacer), incluidos ataques de cross-tenant, SQL injection, exposición de vistas/funciones, fuga en backups/logs e insiders.

## 2. Roles y privilegios

- **Migrator/owner:** dueño de DDL; no usado por solicitudes normales.
- **App runtime:** `LOGIN` limitado a las tablas, secuencias y funciones requeridas; sin `SUPERUSER`, `CREATEROLE` o `BYPASSRLS`.
- **Read-only/BI:** acceso solo a objetos y columnas necesarios; diseñar vistas o réplicas según sensibilidad.
- **PostgREST authenticator:** conexión con capacidad limitada de cambiar a roles permitidos, sin herencia indiscriminada.
- Revisar `GRANT USAGE ON SCHEMA`, `GRANT SELECT/INSERT/UPDATE/DELETE` y defaults para objetos futuros. El rol que crea objetos afecta `ALTER DEFAULT PRIVILEGES`.
- Por defecto, funciones pueden tener `EXECUTE` para `PUBLIC`; revisar y revocar cuando sean sensibles. Verificar privilegios resultantes con el rol de ejecución.
- No resolver seguridad solo con esconder tablas fuera del esquema `api`; funciones mal configuradas pueden exponerlas.

## 3. Row-Level Security

RLS restringe filas **además** de `GRANT`; no cifra datos. PostgreSQL aplica default-deny a roles normales si se habilita RLS sin políticas; propietarios suelen omitirla salvo `FORCE ROW LEVEL SECURITY`, y superusuarios/roles `BYPASSRLS` la omiten.

### Consideraciones obligatorias

1. Separar políticas de lectura y modificación según operaciones; comprobar `USING` y `WITH CHECK` para nuevas filas.
2. Probar `SELECT`, `INSERT`, `UPDATE`, `DELETE`, vistas, funciones y acceso por roles reales.
3. **Nunca** confiar en un `tenant_id` suministrado libremente por usuario como evidencia de autorización. Si una app usa `current_setting('app.tenant_id')`, el contexto debe provenir de backend autenticado y aislado por transacción y el rol de BD no debe estar disponible para SQL arbitrario del cliente. Un GUC personalizado, por sí solo, **no es un límite seguro de autenticación**.
4. Para PostgREST, validar firma/claims JWT, emisión, expiración, pertenencia vigente a tenant y permisos en DB. La presencia de un claim no garantiza autorización de negocio actual.
5. Revisar la interacción entre políticas permisivas (`OR`) y restrictivas (`AND`), y `security_invoker` en vistas en PostgreSQL 15+.
6. RLS no cubre todos los caminos: `TRUNCATE`, `REFERENCES`, funciones privilegiadas, copias administrativas y backups necesitan tratamiento independiente.

### Patrón ilustrativo (no ejecutar sin diseñar autenticación)

```sql
-- ILUSTRACIÓN ÚNICAMENTE. INSEGURO si el usuario puede controlar libremente
-- app.tenant_id por SQL directo o un canal sin autenticar.
-- Requiere tenant derivado de identidad validada en un servicio confiable.
ALTER TABLE app.orders ENABLE ROW LEVEL SECURITY;
CREATE POLICY pol_orders_tenant_select ON app.orders
  FOR SELECT TO app_runtime
  USING (tenant_id = nullif(current_setting('app.tenant_id', true), '')::uuid);
```

No copiar este patrón como mecanismo completo de seguridad: omite los roles, la autenticación y las políticas de escritura, y **debe** revisarse para cada arquitectura.

## 4. Integridad multitenant

Aunque RLS esté bien implementada, usar FKs compuestas `(tenant_id, customer_id)` y restricción de unicidad `(tenant_id, id)` donde exista prohibición de referencias cruzadas. Probar asignación de FK de otro tenant, re-parenting y cascadas. Mantener tests de acceso negativos en CI con credenciales equivalentes a las reales.

## 5. Funciones, vistas y búsquedas

- Preferir funciones `SECURITY INVOKER`; `SECURITY DEFINER` necesita propietario mínimo, `search_path` seguro y `EXECUTE` restringido.
- En PostgreSQL 15+, `WITH (security_invoker = true)` en vistas hace que permisos y RLS de tablas subyacentes se evalúen para el invocador, sujeto a sus restricciones. En versiones anteriores se necesita estrategia distinta.
- Qualificar nombres internos sensibles `app.table`; no depender de search_path writable.
- SQL dinámico debe usar parámetros e identificadores con quoting seguro (`format('%I', ...)`, etc.); jamás concatenar input libre.

## 6. Protección de datos

Clasificar PII, credenciales, datos financieros y regulados. Limitar recolección, permisos, exportaciones, retención y backups. Cifrar en tránsito cuando corresponda, administrar certificados, secretos fuera del repositorio, rotación, logging redactado y datasets anonimizados para IA/QA. Los logs de consultas y `EXPLAIN` pueden revelar datos reales; sanitizar.

## 7. Matriz de pruebas de autorización

| Escenario | Resultado esperado |
|---|---|
| Usuario A consulta registro de tenant B | Denegado/no visible |
| Usuario A inserta `tenant_id` de B | Denegado |
| Usuario A cambia FK hacia entidad de B | Error por FK / autorización |
| Rol runtime intenta `DROP TABLE` | Denegado |
| Anónimo invoca función privada | Denegado |
| Vista expuesta intenta leer datos restringidos | Denegado/no visible según contrato |
| Admin autorizado opera dentro de alcance | Permitido y auditado cuando corresponda |

La verificación debe realizarse con conexiones reales de cada rol y sin asumir que la sesión de superusuario prueba las políticas.
