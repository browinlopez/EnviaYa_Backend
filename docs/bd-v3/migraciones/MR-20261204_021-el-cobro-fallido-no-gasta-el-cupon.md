# Migration Review — 2026_12_04_000023 (el cobro fallido no gasta el cupón)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** regla del dueño del 2026-12-04, «no contar los intentos fallidos»
  ([ADR-006](../adr/ADR-006-pagos.md), hecho 12) — rama `fix/v3-cupon-del-cobro-fallido` → `v3/postgres`
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** reemplazo de una función de trigger y de una vista, sin tocar datos
- **Status:** applied (local) — aprobado por el dueño (2026-12-04)

## Scope and DDL

VERIFIED: el pedido con pasarela nace `draft` con su fila en `sale_discounts` (ADR-006 hecho 3). Si Bold no
abre el cobro o lo rechaza, el pago queda `failed` y la venta sigue `draft`, escondida. `guard_sale_discount`
y `v_coupon_usage` solo descontaban lo `cancelled`, así que el intento fallido seguía gastando el cupón y el
reintento recibía 422.

Regla nueva (la misma en los dos objetos y en la app): una fila cuenta como uso si su venta cumple

```sql
s.status IN ('pending','confirmed','completed')
OR (s.status='draft' AND EXISTS(SELECT 1 FROM app.payments p
                                WHERE p.sale_id=s.id AND (p.status='succeeded'
                                  OR (p.status='pending' AND p.created_at>now()-interval '60 minutes'))))
```

- `CREATE OR REPLACE FUNCTION app.guard_sale_discount()`: igual que antes salvo esa condición, en el tope
  total y en el de cada persona del cupón y en el tope de la promoción.
- `CREATE OR REPLACE VIEW app.v_coupon_usage`: mismas columnas, `reserved_or_used` con la misma condición.

El borrador que todavía espera a Bold tiene su pago `pending` y sigue apartando el uso: dos pedidos a la vez
no pasan el tope (el trigger bloquea la fila del cupón). Solo durante 60 minutos desde que se abrió el pago:
un QR o un PSE que nadie paga no retiene el uso para siempre ni deja agotar una promoción abriendo cobros
sin pagar. Si Bold aprueba después y el último uso ya se dio, el tope se pasa en uno (riesgo aceptado). El
plazo está en la migración y en `DescuentoDeLaVenta::MINUTOS_QUE_APARTA_EL_COBRO`. La venta del mismo pedido aún no tiene pago cuando
se inserta su descuento, pero tampoco se cuenta a sí misma (el trigger es `BEFORE INSERT`).

Alternativa descartada: cancelar el borrador fallido. Saldría en el historial del vecino como cancelado.

## Compatibility and data

- **Existing code compatibility:** `DescuentoDeLaVenta::soloLasQueCuentan` aplica la misma condición en
  `Coupon` (usos y tope por persona), `Promotion` (usos) y los canjes del tablero de mercadeo.
- **Data migration/backfill:** ninguno. Los borradores migrados de v2 sin pago vivo dejan de contar.
- **API impacts:** ninguno en la forma; un cupón usado en un intento fallido vuelve a estar disponible.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `CREATE OR REPLACE` toma un bloqueo corto del catálogo | sin reescritura de tablas |
| Costo del conteo | el `EXISTS` usa `idx_payments_sale_status (sale_id,status)` | una fila por venta en borrador |

## Verification

- [x] Aplicada en la base local y en la de pruebas; `migrate:rollback --step=1` y aplicada otra vez.
- [x] `integridad.sql`: casos nuevos (esperando aparta, el fallido y el de más de una hora sueltan, la vista igual).
- [x] `tests/V3/Pagos/BoldDespuesDelCommitTest.php` y `tests/V3/Pagos/CuponDelCobroFallidoTest.php`;
  suite V3 completa.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\sf app.guard_sale_discount` y `\d+ app.v_coupon_usage`.
4. Failure response: `migrate:rollback` de la migración (vuelve a «todo menos lo cancelado»).

**Human approval:** dueño del producto, 2026-12-04.
