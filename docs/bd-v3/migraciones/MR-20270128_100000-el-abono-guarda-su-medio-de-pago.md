# MR 2027-01-28 10:00 — El abono guarda su medio de pago

**Migración:** `2027_01_28_100000_el_abono_guarda_su_medio_de_pago.php` · aditiva.

- `store_credit_movements.payment_method_id` (FK a `payment_methods`, nula): con qué medio de la tienda pagó el
  cliente su abono al fiado. Es uno de los medios activos de la tienda (los del Mostrador, sin el fiado).
- `ck_store_credit_movements_payment_method_abono`: solo el abono lleva medio; el cargo y el reverso no.
- Índice `idx_store_credit_movements_payment_method_id` para la llave foránea.

**Datos:** sin reescribir la tabla ni backfill: los movimientos son inmutables (`trg_store_credit_movements_immutable`).
Los abonos de antes se leen así: `paid_with = 'efectivo'` cuenta como efectivo (1), `paid_with = 'transferencia'`
como transferencia (4) y los que no tienen ninguno quedan como «no se sabe»: nunca se cuentan como efectivo en la caja.
Los abonos nuevos en efectivo o transferencia siguen llenando también `paid_with`.

**Volver atrás:** `down()` quita el índice, el CHECK, la FK y la columna. Se pierde el medio de los abonos por QR o
datáfono; los de efectivo y transferencia conservan `paid_with`, así la caja del día sigue cuadrando.
