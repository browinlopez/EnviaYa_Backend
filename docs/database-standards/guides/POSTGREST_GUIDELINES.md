# PostgREST Guidelines — API REST sobre PostgreSQL

**Aplica solamente si el sistema usa PostgREST.** PostgreSQL es motor de base de datos; PostgREST construye una API HTTP a partir de esquemas, vistas y funciones expuestas. [Norma maestra](../POSTGRESQL_STANDARDS.md).

## 1. Diseño de exposición

```text
Client (HTTP)
  -> Reverse proxy / TLS / rate limits
  -> PostgREST (validación JWT y selección de rol)
  -> api schema (vistas / RPC deliberadas)
  -> app schema (datos internos / restricciones / RLS)
```

- Exponer esquemas específicos (`db-schemas = "api"`) y revisar `USAGE`/grants. No publicar todo `public` solo por comodidad.
- Preferir vistas con contratos estables y RPC explícitas en vez de exponer automáticamente todo el modelo interno.
- No confundir ocultamiento de schema con autorización: funciones, vistas y privilegios importan.

## 2. Autenticación y autorización

PostgREST puede usar un rol `authenticator` de conexión y cambiar a un rol de BD anónimo o autenticado. Configurar autenticación JWT con firma, audiencia, emisor, expiración y política de rotación conforme a la versión/despliegue; validar que claims sean emitidos por parte confiable.

Separar `authenticator`, `web_anon`, `web_user` (nombres ilustrativos), y roles propietarios. Roles de API **sin** `SUPERUSER`/`BYPASSRLS`. Revisar grant `USAGE ON SCHEMA api`, acciones sobre vistas/tablas y `EXECUTE` en funciones. La pertenencia al tenant no puede derivarse solamente de un parámetro HTTP editable por el cliente.

## 3. Vistas y RLS

En PostgreSQL 15+, `CREATE VIEW ... WITH (security_invoker = true)` evalúa permisos de tablas base con el invocador; por tanto, debe contar con los privilegios adecuados y las políticas requeridas. Si la vista se crea con seguridad normal de propietario, puede haber diferencias de acceso. **Probar ambas con roles reales.**

```sql
-- Ejemplo de contrato. Requiere app.customers, política RLS (si aplica)
-- y permisos explícitos para el rol invocador sobre vistas y tablas base.
CREATE SCHEMA IF NOT EXISTS api;
CREATE VIEW api.customer_directory
WITH (security_invoker = true)
AS
SELECT id, full_name
FROM app.customers;
```

No desplegar esta vista en forma pública sin revisar privacidad y grants. En versiones anteriores a PostgreSQL 15, adaptar diseño; no asumir soporte de `security_invoker`.

## 4. RPC y funciones

- Dar `EXECUTE` solo a roles autorizados (revisar defaults de funciones).
- Mantener preferentemente `SECURITY INVOKER`; `SECURITY DEFINER` exige auditoría de propietario y `SET search_path` seguro.
- Validar entrada, retorno, límites de cardinalidad, costos de consulta, errores y side-effects.
- Publicar únicamente funciones deliberadas; evitar RPC administrativas en el API schema.
- Las operaciones de negocio complejas pueden usar transacciones en funciones revisadas, sin saltarse autorizaciones.

## 5. Contrato de API y versionamiento

Especificar paths/recursos, filtros permitidos, orden/paginación, objetos expuestos, semántica de PATCH/POST, códigos esperados y reglas de autorización. Cambios de columnas de una vista expuesta equivalen potencialmente a cambios de contrato. Usar compatibilidad por fases en apps móviles que tardan en actualizarse.

## 6. Observabilidad y protección del borde

TLS, timeouts, límites de tamaño/paginación, rate limiting en proxy, logs sin datos sensibles, monitoreo p95, pools y conexiones. Un endpoint de filtro genérico puede permitir consultas caras: identificar rutas críticas y controlar exposición de recursos.

## 7. Pruebas requeridas

- Sin token: operaciones solo permitidas para anónimo.
- Token válido: permisos del rol y scope correcto.
- Token expirado/firma inválida/rol no autorizado: acceso denegado.
- Tenant A no puede leer/modificar tenant B a través de tablas, vistas o RPC.
- Función expuesta no permite modificar otra cuenta ni saltar auditoría.
- Versión antigua de cliente sigue funcionando durante expand/contract.

## 8. Fuentes

[PostgREST Schemas](https://docs.postgrest.org/en/stable/references/api/schemas.html) · [PostgREST Authentication](https://docs.postgrest.org/en/stable/references/auth.html) · [PostgreSQL CREATE VIEW](https://www.postgresql.org/docs/current/sql-createview.html). Revisar la versión real desplegada de PostgREST.
