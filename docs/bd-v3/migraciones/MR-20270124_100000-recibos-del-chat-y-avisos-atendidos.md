# MR 2027-01-24 10:00 — Recibos del chat y avisos atendidos

**Migración:** `2027_01_24_100000_recibos_del_chat_y_avisos_atendidos.php` · aditiva.

- `messages.client_key`: la clave que pone la app a cada mensaje. El índice único por persona impide guardarlo dos veces.
- `messages.reply_to_message_id`: a cuál mensaje responde. Si ese se borra, queda vacío.
- `chat_participants.last_delivered_message_id`: hasta dónde le llegó. Arranca igual a `last_read_message_id`.
- `notifications.attended_at` y `attended_as`: cuándo y cómo se atendió (leído, aceptado, cancelado…). Los avisos viejos quedan sin estado.

**Volver atrás:** `down()` quita las columnas. Se pierden los recibos, las citas y el estado de los avisos; los mensajes se quedan.
