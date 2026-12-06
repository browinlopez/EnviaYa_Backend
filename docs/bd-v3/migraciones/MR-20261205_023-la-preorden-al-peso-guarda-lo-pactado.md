# Migration Review — 2026_12_05_000025 (la preorden al peso guarda lo pactado)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Ticket / author / reviewer:** hallazgo de la prueba de punta a punta del 2026-12-05
  ([ADR-005](../adr/ADR-005-pedidos-y-ventas.md), hecho 5) — rama `fix/v3-preorden-guarda-lo-pactado` → `v3/postgres`
- **Deploy environment:** local y CI (no producción)
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** dos columnas nulas con sus checks y reemplazo de una vista, sin tocar datos
- **Status:** applied (local) — aprobado por el dueño (2026-12-05)

## Scope and DDL

VERIFIED: en la tarjeta del chat, una línea al peso (`pedido_por = cantidad`, `requested_qty`) o por valor
(`pedido_por = valor`, `requested_value`) trae en `quantity` cuántas veces se tocó el producto, no el peso.
`preorder_items` guardaba ese `quantity`, así que `quoted_total`, los eventos y el «monto pagado» del panel
salían como precio × toques (12.400 en la tabla por 15.200 pactados).

```sql
ALTER TABLE app.preorder_items
    ADD COLUMN requested_by_unit text,          -- 'cantidad' | 'valor'; NULL en lo que va por unidad
    ADD COLUMN agreed_amount numeric(16,2),     -- la plata pactada de la línea al peso
    ADD CONSTRAINT ck_preorder_items_requested_by_unit CHECK (requested_by_unit IN ('cantidad','valor')),
    ADD CONSTRAINT ck_preorder_items_agreed_amount CHECK (agreed_amount >= 0 AND agreed_amount <> 'NaN'::numeric),
    ADD CONSTRAINT ck_preorder_items_weighed_agreement CHECK ((requested_by_unit IS NULL) = (agreed_amount IS NULL));
CREATE OR REPLACE VIEW app.v_preorder_totals ... coalesce(sum(coalesce(i.agreed_amount, round(i.quantity*i.unit_price,2))),0) AS quoted_total ...
```

`quantity` de una línea al peso pasa a ser el peso pedido en la unidad de la tarjeta (por valor, valor ÷
precio a milésimas). Con 3 decimales el peso × precio no da exacto lo pactado (15.200 ÷ 12.400 = 1,226 →
15.202,40) y `unit_price` tiene 2 decimales, por eso el importe va en `agreed_amount` y manda sobre
`quantity × unit_price`. Mismo nombre y valores que `sale_items.requested_by_unit`.

Alternativa descartada: `unit_price` con 4 decimales como en `sale_items`. Cambiaría el precio que pinta la
tarjeta y el que se cobra como precio pactado.

## Compatibility and data

- **Existing code compatibility:** `PreordenDelChat::lineaPactada` arma la línea (chat y migración de datos);
  `Preorden::total()` y el pago usan `LineaDePreorden::importe()`. La tarjeta del chat sale igual.
- **Data migration/backfill:** ninguno en la base V3 (no hay producción); el paso `Comunicacion` de la
  migración de datos ya arma las líneas con la regla nueva.
- **API impacts:** ninguno en la forma; los totales del panel y de los eventos ahora son lo pactado.

## Operational risk

| Risk | Estimate/evidence | Mitigation |
|---|---|---|
| Lock | `ALTER TABLE ... ADD COLUMN` nula sin default y checks sobre una tabla chica | sin reescritura |
| Filas viejas | quedan con `requested_by_unit` y `agreed_amount` nulos | se leen como antes (cantidad × precio) |

## Verification

- [x] Aplicada en la base de pruebas; `migrate:rollback --step=1` y aplicada otra vez.
- [x] `tests/V3/Ventas/PreordenAlPesoTest.php` (nueva), `PreordenDelChatTest`, `PreordenSinDuplicadosTest`,
  `TransformacionesTest`; suite V3 completa.
- [ ] Applied on pre-migration representative dataset — no aplica (base nueva).

## Deployment & recovery

1. Preflight: base V3 aprovisionada.
2. Apply: migraciones V3 con el dueño del esquema.
3. Postflight: `\d+ app.preorder_items` y `\d+ app.v_preorder_totals`.
4. Failure response: `migrate:rollback` de la migración (vuelve la vista de antes y se quitan las columnas).

**Human approval:** dueño del producto, 2026-12-05.
