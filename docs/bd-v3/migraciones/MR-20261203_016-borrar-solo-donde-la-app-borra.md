# Migration Review — 2026_12_03_000018 (borrar solo donde la app borra)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** módulo 3.8 «finanzas y caja» (rama `feature/v3-finanzas` → `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** permisos del rol de runtime (sin DDL de tablas)
- **Status:** applied (local) — aprobado en [ADR-009](../adr/ADR-009-finanzas-y-caja.md) §5 (y pendiente de
  ADR-007); la lista exacta de tablas, **pendiente del OK del dueño** (hechos de ADR-009)

## Scope and DDL

VERIFIED: la migración 000002 le dio al rol de la app `DELETE` sobre todo `app` (salvo saldos, historiales y
catálogo de roles). La app nunca borra dinero, papeles ni historial, así que ese permiso solo servía para
un error o un ataque. Se buscaron en el código todos los `->delete()`, `destroy`, `sync` y `DELETE FROM`
(`app/`, comandos y middleware) y se dejó `DELETE` solo donde se usa.

```sql
REVOKE DELETE ON ALL TABLES IN SCHEMA app FROM vecipaya_app;
GRANT DELETE ON app.<44 tablas de CON_BORRADO> TO vecipaya_app;
ALTER DEFAULT PRIVILEGES IN SCHEMA app REVOKE DELETE ON TABLES FROM vecipaya_app;
```

Conservan `DELETE` (y quién borra):

| Grupo | Tablas | Código |
|---|---|---|
| Laravel | `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`, `personal_access_tokens` | framework, cierre de sesión, bloqueo y baja de cuenta |
| Idempotencia y dispositivos | `idempotency_keys`, `device_tokens` | `IdempotenciaDelDinero`, `DeviceTokenController`, `BajaDeLaCuenta` |
| Podas | `notifications`, `courier_location_history` | `avisos:podar`, `ubicaciones:podar`, retiro de una promoción |
| Vínculos y preferencias | `business_user_favorites`, `business_customers`, `business_owners`, `user_roles`, `areas`, `area_modules`, `platform_settings` | favoritos, afiliaciones, dueños, roles, áreas, ajustes restablecidos |
| Catálogo | `categories`, `business_categories`, `category_business_categories`, `product_groups`, `product_aliases`, `promotion_products`, `media_files` | panel de categorías, variantes, alias, promociones, fotos |
| Conjuntos | `residential_complexes`, `complex_towers`, `complex_units`, `complex_unit_memberships`, `complex_entry_requests` | borrar un conjunto sin residentes (ADR-008 hecho 11) |
| Moderación | `business_reviews`, `courier_reviews`, `user_reviews`, `courier_documents` | panel de reseñas y de documentos SST |
| Borradores | `preorder_items`, `settlement_items` | preorden del chat; anular un corte en borrador |
| Gastos | `business_expenses`, `monthly_expenses` | quitar un gasto del mes (hecho de ADR-009) |
| Mercadeo | `coupons`, `banners`, `advertisers`, `ad_campaigns`, `featured_businesses` | solo lo que nada cita; lo demás se retira |

Las acciones `ON DELETE CASCADE` (p. ej. `banner_events` al borrar un banner) las ejecuta PostgreSQL con
el dueño de la tabla: no necesitan el permiso. `torre:simular --limpiar` (solo local) borra sus personas
de prueba con la conexión del migrador.

## Compatibility and data

- **Existing code compatibility:** pruebas V3 completas en verde con el permiso quitado; dos pruebas que
  borraban una factura para simular una emisión perdida ahora simulan la caída del servicio.
- **Data migration/backfill:** no hay.
- **API impacts:** ninguno.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Código nuevo que borre en otra tabla | falla con 42501 en sus pruebas (el rol de las pruebas es el de la app) | agregar la tabla a `CON_BORRADO` en una migración nueva, con su motivo |
| Tabla nueva sin `DELETE` | `ALTER DEFAULT PRIVILEGES` ya no lo da | igual que arriba |

## Verification

- [x] Aplicada en `vecipaya_v3` y `vecipaya_v3_test` (`scripts/v3-local.ps1`).
- [x] `integridad.sql`: 11 casos nuevos con el rol de la app (pagos, ventas, facturas, giros, consignaciones,
      fiado, PQRS y personas se rechazan con 42501; avisos, favoritos y sesiones se aceptan). 63 de 63 pasan.
- [x] `tests/V3/Finanzas/PermisosDeBorrarTest`: 18 tablas rechazadas, 8 aceptadas y la lista de la migración
      igual a lo que el rol puede borrar.
- [x] `down()` devuelve el permiso como lo dejó la 000002.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada, migración 000002 aplicada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\dp app.payments` sin `d` para el rol de la app; `integridad.sql`.
4. Failure response: `migrate:rollback` de la migración.

**Human approval:** pendiente (dueño del producto).
