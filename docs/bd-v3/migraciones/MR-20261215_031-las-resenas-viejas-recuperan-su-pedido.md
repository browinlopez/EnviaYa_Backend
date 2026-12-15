# Migration Review — 2026_12_15_000031 (las reseñas viejas recuperan su pedido)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** recorrido de videos (2026-12-15): con `000030` las reseñas nuevas guardan su
  pedido, pero las de antes quedaron con `sale_id` nulo y sus pedidos siguen con `has_review = 0` y «Calificar»
  — rama `fix/resenas-viejas-recuperan-su-pedido` → `main`
- **Deploy environment:** local y CI; producción con el despliegue de `main`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** solo datos (relleno de `sale_id`), sin DDL
- **Status:** applied (local)

## Scope

VERIFIED: ni `business_reviews` ni `courier_reviews` tienen columna que diga el pedido (en la V2 tampoco: la
carga `MigracionV3/Pasos` no trae ninguna). No hay referencia directa que copiar. Lo único que hay es quién
calificó (`buyer_id`), a quién (`business_id` / `courier_id`) y cuándo (`created_at`).

Por eso la reseña se ata SOLO cuando no hay otra opción:

- **Tienda:** el comprador tiene **una sola** reseña sin pedido en esa tienda, y **un solo** pedido suyo de esa
  tienda entregado (`status = 'completed'`) antes de la reseña (`completed_at <= created_at`) y sin reseña.
- **Domiciliario:** lo mismo, con el domiciliario que lo llevó (la última `delivery_assignments` del pedido que no
  terminó en `returned_to_store`, como `OrdersSales::domiciliary`).

Se deja sin pedido todo lo que tenga duda: dos reseñas del mismo comprador a la misma tienda (con E6 se podía
calificar dos veces el mismo pedido), dos pedidos entregados posibles, una reseña anterior a toda entrega o un
pedido que ya tiene su reseña. Esas siguen como hoy (sin pedido); la app las trata igual que antes.

## Compatibility and data

- **Existing code compatibility:** no cambia código. `has_review` pasa a 1 en los pedidos atados.
- **Idempotencia:** volver a correrla no ata nada nuevo (las ya atadas salen de la cuenta).
- **Volumen:** dos `UPDATE … FROM` sobre tablas de reseñas pequeñas; usan `idx_*_buyer_id` y `uq_*_sale_id`.
- **API impacts:** ninguno.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Atar una reseña al pedido equivocado | solo con una reseña y un pedido posibles | lo dudoso queda sin pedido |
| Lock | un `UPDATE` por tabla, filas de reseñas | sin reescritura de tabla |

## Verification

- [x] Aplicada en la base de pruebas; `migrate:rollback --step=1` y aplicada otra vez.
- [x] `tests/V3/Negocios/ResenasViejasRecuperanSuPedidoTest.php`: ata el caso claro (tienda y domiciliario,
      `has_review = 1`), es idempotente y no ata los dudosos.
- [ ] Applied on pre-migration representative dataset — no se corrió sobre la copia de producción.

## Deployment & recovery

1. Preflight: `000030` aplicada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `SELECT count(*) FROM app.business_reviews WHERE sale_id IS NULL` (y en `courier_reviews`).
4. Failure response: `down()` no hace nada: no se sabe cuáles ató ella y cuáles la app, y el pedido puesto no
   rompe nada. Si hiciera falta deshacer, se ponen en nulo los `sale_id` de reseñas con `created_at` anterior al
   despliegue de `000030`.
