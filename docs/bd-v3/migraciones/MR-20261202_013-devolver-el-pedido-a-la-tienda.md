# Migration Review — 2026_12_02_000015 (devolver el pedido a la tienda)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** módulo 3.6 «logística» (rama `feature/v3-logistica` → `v3/postgres`)
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** un CHECK ampliado y una función de trigger reemplazada (una transición nueva)
- **Status:** applied (local) — decisión aprobada en [ADR-007](../adr/ADR-007-logistica.md) §1; la forma
  exacta de la guarda, **pendiente del OK del dueño** (hecho 1 de ADR-007)

## Scope and DDL

ADR-007 §1: «se puede devolver un pedido despachado a la tienda, y queda el rastro». VERIFIED en la V3:
`guard_fulfillment` no deja pasar de `dispatched` a `ready` y `ck_delivery_events_type` no tiene un tipo
para la devolución. Sin el cambio, «soltar» respondía 422 (hecho 12 de ADR-005).

```sql
ALTER TABLE app.delivery_events DROP CONSTRAINT ck_delivery_events_type;
ALTER TABLE app.delivery_events ADD CONSTRAINT ck_delivery_events_type CHECK (event_type IN
  ('assigned','accepted','picked_up','arrived','delivered','failed','cancelled','returned_to_store'));
CREATE OR REPLACE FUNCTION app.guard_fulfillment() …  -- dispatched → ready solo devuelto a la tienda
```

`dispatched` → `ready` pasa solo si, a la vez:

- no queda ninguna asignación viva del pedido (`ended_at IS NULL`);
- la última asignación (`max(id)`) terminó con `end_reason = 'returned_to_store'` y tiene su evento
  `returned_to_store` (el motivo va en `notes`);
- `dispatched_at` vuelve a `NULL` (el siguiente despacho pone la suya).

El resto de la función no cambia. `arrived` → `ready` sigue prohibido: en la puerta, lo que no se entrega
es una novedad (estado 6).

## Compatibility and data

- **Existing code compatibility:** `CicloDeLaVenta::devolverALaTienda` escribe en este orden: evento
  `returned_to_store` con el motivo → asignación cerrada (`ended_at`, `end_reason`) → entrega a `ready`
  sin `dispatched_at`, `arrived_at`, `promised_minutes` ni huella del PIN. Otro domiciliario la toma con
  una asignación nueva (`guard_delivery_assignment` ya lo permitía).
- **Data migration/backfill:** no hay.
- **API impacts:** ninguno. `POST /v1/domiciliaries/orders/{id}/soltar` responde lo de antes; después de
  «Llegué» responde 422 con el mensaje que pide reportar una novedad.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock/rewrite | `ADD CONSTRAINT` valida `delivery_events` (tabla nueva, vacía en producción) | — |
| `down()` con devoluciones guardadas | el CHECK viejo no admite `returned_to_store` y el `ADD CONSTRAINT` falla | revertir solo en local o borrar esos eventos antes |

## Verification

- [x] Applied from empty database; `integridad.sql` 47/47 (volver a «listo» con la asignación viva, sin el
      evento o sin borrar la hora del despacho se rechaza; devuelto a la tienda pasa y otro viaje entra).
- [x] `down()` probado en `vecipaya_v3_test` y aplicada otra vez.
- [x] Pruebas `tests/V3/Logistica/DevolverALaTiendaTest`.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\sf app.guard_fulfillment` y `\d app.delivery_events`.
4. Failure response: `migrate:rollback` de la migración o recrear la base local.

**Human approval:** pendiente (dueño del producto).
