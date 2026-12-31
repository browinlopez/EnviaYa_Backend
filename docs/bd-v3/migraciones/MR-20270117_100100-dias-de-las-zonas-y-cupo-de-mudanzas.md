# MR 2027-01-17 10:01 — Días de las zonas y cupo de mudanzas

**Migración:** `2027_01_17_100100_dias_de_las_zonas_y_cupo_de_mudanzas.php` · aditiva, salvo un índice que se quita.

- `complex_areas.weekdays`: qué días se reserva cada zona (1 lunes, 7 domingo). De fábrica, todos.
- `complex_move_settings.max_at_once` y `max_per_unit`: cuántas mudanzas caben a la vez y cuántas pendientes puede
  tener un apartamento. De fábrica, 1 y 2; entre 1 y 10.
- Se quita `ux_complex_moves_turno`: con cupo mayor que uno ya no aplica. El cupo se cuenta con la fila de
  `complex_move_settings` bloqueada, así dos aprobaciones a la vez pasan de a una.

**Volver atrás:** `down()` quita las columnas y repone el índice. Falla si ya hay dos mudanzas confirmadas en el mismo turno.
