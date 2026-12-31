# MR 2027-01-23 10:00 — Cuota automática, intereses de mora y multas

**Migración:** `2027_01_23_100000_cuota_automatica_y_multas.php` · aditiva.

- `complex_fee_settings`, `complex_unit_fees` y `complex_unit_extras`: cómo se calcula la cuota, los apartamentos con un valor distinto y los cobros fijos (parqueadero, depósito).
- `complex_late_rates`: la tasa de mora de cada mes. Sin tasa no se cobran intereses.
- `complex_charge_runs`: qué meses ya se cobraron. El índice único impide cobrar dos veces el mismo.
- `complex_charges`: los cobros que pone el sistema. Cuentan si son **posteriores al corte vigente**, igual que los pagos. No se borran: se anulan con motivo.
- `complex_balances`: admite un valor negativo solo con el concepto «Saldo a favor».
- `complex_fine_settings` y `complex_fines`: la multa sale de un llamado, se puede apelar y solo se cobra en firme. Se borra con el llamado, a los dos años de cerrado; el cobro se queda.
- `complex_incidents`: desde cuándo sabe el apartamento que puede terminar en multa, y por cuál norma.

**Volver atrás:** `down()` quita las tablas y columnas. Se pierden los cobros y las multas: sacar copia antes. El control de «Saldo a favor» se queda, porque puede haber filas que lo usen.
