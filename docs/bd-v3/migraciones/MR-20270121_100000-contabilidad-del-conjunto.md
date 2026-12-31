# MR 2027-01-21 10:00 — Contabilidad del conjunto

**Migración:** `2027_01_21_100000_contabilidad_del_conjunto.php` · aditiva.

- `complex_ledger_categories`: categorías de ingreso y de gasto de cada conjunto. Se desactivan, no se borran.
- `complex_ledger_entries`: gastos e ingresos anotados a mano. Se anulan con motivo, no se borran.
- `complex_budgets`: presupuesto del año por categoría de gasto.
- `complex_ledger_closings`: meses cerrados y quién los reabrió. Un mes cerrado no admite cambios.
- `complex_ledger_settings`: si los vecinos ven el resumen de los meses cerrados. De fábrica, no.
- `complex_payments.voided_at`: cuándo se anuló un pago. Los pagos confirmados cuentan como ingreso en el mes en que se
  confirman, y su anulación resta en el mes en que se anula. Así ninguno cambia un mes ya cerrado.
- El soporte de un gasto va en `media_files` (`complex_ledger_entry`) y se borra al año. El movimiento se queda.

**Volver atrás:** `down()` quita las tablas y la columna. Se pierde la contabilidad anotada: sacar copia antes.
