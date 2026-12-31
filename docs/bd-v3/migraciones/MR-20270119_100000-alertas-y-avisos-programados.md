# MR 2027-01-19 10:00 — Alertas y avisos programados del conjunto

**Migración:** `2027_01_19_100000_alertas_y_avisos_programados.php` · aditiva.

- `complex_notice_settings`: entre qué horas salen los avisos automáticos y cuándo suena la alarma de vehículos.
  Sin fila vale lo de siempre: de 8:00 a. m. a 8:00 p. m., y 3 horas adentro desde las 5:30 p. m.
- `complex_alert_settings`: qué alertas tiene prendidas cada conjunto, con sus días y su hora.
- `complex_alert_sends`: qué alerta ya salió, para no repetirla. Se borra a los 60 días, por eso lleva `GRANT DELETE`.
- `complex_scheduled_notices`: comunicados que salen solos una vez, cada semana o cada mes.
- `complex_announcements.audience`: a quién va el comunicado. Los que ya existen quedan en `todos`.

**Volver atrás:** `down()` quita las tablas y la columna. Se pierden los avisos programados.
