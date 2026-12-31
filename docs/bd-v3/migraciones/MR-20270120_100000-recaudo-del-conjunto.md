# MR 2027-01-20 10:00 — Recaudo del conjunto

**Migración:** `2027_01_20_100000_recaudo_del_conjunto.php` · aditiva.

- `complex_payment_settings`: cómo se le paga a cada conjunto (cuenta, llave, enlace) y qué día vence la cuota.
  La plata va directo a esa cuenta: VeciPa'Ya no la recibe.
- `complex_payments`: cada pago con su estado y su número de recibo. No se borra: se rechaza o se anula con motivo.
- El comprobante va en `media_files` (`complex_payment`) y se borra 90 días después de decidido. El pago se queda.
- El saldo no se guarda: es el corte vigente de la cartera menos los pagos confirmados con fecha posterior.

**Volver atrás:** `down()` quita las dos tablas. Se pierde el historial de pagos: sacar copia antes.
