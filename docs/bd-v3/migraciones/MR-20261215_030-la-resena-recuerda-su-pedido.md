# Migration Review — 2026_12_15_000030 (la reseña recuerda su pedido)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** E6 del recorrido del comprador para los videos (2026-12-15): un pedido
  ya calificado seguía con «Calificar» y se podía calificar otra vez — rama `fix/una-calificacion-por-pedido` → `main`
- **Deploy environment:** local y CI; producción con el despliegue de `main`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** aditiva (columna nullable, FK, CHECK e índices únicos parciales), sin tocar datos
- **Status:** applied (local)

## Scope and DDL

VERIFIED: `business_reviews` y `courier_reviews` no tenían la venta (ADR-005 hecho 11), así que
`has_review` salía siempre en 0, la app volvía a ofrecer «Calificar» y el servidor guardaba otra reseña.

- `ALTER TABLE app.business_reviews ADD COLUMN sale_id bigint` + `fk_business_reviews_sale_id`
  (`REFERENCES app.sales (id) ON DELETE RESTRICT`, como el resto de FK a `sales`) +
  `ck_business_reviews_sale_id_nonnegative`.
- Lo mismo en `app.courier_reviews`.
- `uq_business_reviews_sale_id` y `uq_courier_reviews_sale_id`: únicos parciales `(sale_id) WHERE sale_id IS
  NOT NULL`. Una reseña de la tienda y una del domiciliario por pedido; las reseñas sin pedido (las de antes y
  las de una app vieja que no manda `order_id`) siguen permitidas. También sirven de índice de la FK.

## Compatibility and data

- **Existing code compatibility:** `POST /v1/reviews/store` guarda `sale_id` cuando `order_id` es un pedido del
  comprador y de esa tienda o ese domiciliario; si no, se comporta como antes. Una segunda reseña del mismo
  tipo para el mismo pedido responde 409. `has_review` del pedido vale 1 si tiene alguna reseña.
- **Data migration/backfill:** ninguno. Las reseñas ya guardadas quedan sin pedido (`sale_id` nulo): no hay
  forma segura de saber de qué pedido eran.
- **API impacts:** aditivos. `sale_id` no se publica en la reseña (oculto en el modelo).

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `ADD COLUMN` nullable sin default y `CREATE INDEX` sobre tablas pequeñas | sin reescritura |
| Costo de `has_review` | una consulta con dos `EXISTS` por índice; el historial precarga en una sola | `OrdersSales::precargarResenas` |

## Verification

- [x] Aplicada en la base de pruebas; `migrate:rollback --step=1` y aplicada otra vez.
- [x] `tests/V3/Negocios/UnaCalificacionPorPedidoTest.php`; Contrato y Seguridad.
- [ ] Applied on pre-migration representative dataset — no aplica.

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d app.business_reviews` y `\d app.courier_reviews`.
4. Failure response: `migrate:rollback` de la migración (vuelve a reseñas sin pedido).
