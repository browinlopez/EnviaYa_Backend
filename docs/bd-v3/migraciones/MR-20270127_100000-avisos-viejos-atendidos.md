# MR 2027-01-27 10:00 — Avisos viejos atendidos

**Migración:** `2027_01_27_100000_avisos_viejos_atendidos.php` · solo datos, sin cambios de esquema.

- Los avisos creados antes de `AvisosAtendidos` quedaron sin estado (MR 2027-01-24) y la app los seguía mostrando en «Pendientes» aunque el pedido ya se había entregado o cancelado.
- Avisos de pedido de los tipos que `AvisosAtendidos` resuelve antes del último paso, con el pedido `completed` o `cancelled`: quedan leídos y atendidos como `entregado` o `cancelado`.
- Avisos del chat (`mensaje_nuevo`, `preorden_respondida`) cuyo mensaje ya leyó esa persona: quedan leídos y atendidos como `leido`.
- No toca los del último paso (`pedido_entregado`, `pedido_cancelado`), que esperan a que se lean, ni los que ya tenían estado.

**Volver atrás:** `down()` no hace nada: no se puede distinguir lo marcado aquí de lo leído a mano. Es inofensivo: son avisos de pedidos terminados y de mensajes ya leídos.
