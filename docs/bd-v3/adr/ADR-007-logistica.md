# ADR-007: Logística en la V3 — asignaciones con historial y GPS con vencimiento

- **Status:** approved
- **Date:** 2026-12-02
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.6 (rama `v3/postgres`)
- **Review date:** al pasar el módulo de conjuntos y comunicación (3.7)

## Context

- VERIFIED (módulo 3.4): hoy el pedido guarda un solo `domiciliary_id`. En la V3 cada asignación es
  una fila de `delivery_assignments`, con inicio y fin, y lo que pasa en la entrega va en
  `delivery_events` y `delivery_proofs`. El trigger `guard_fulfillment` no deja que una entrega
  `dispatched` vuelva a `ready`.
- VERIFIED: hoy un domiciliario puede devolver a la tienda un pedido que ya despachó, para que otro
  lo lleve.
- VERIFIED: la V3 guarda las posiciones en `courier_location_history` y la actual se lee de
  `v_courier_current_locations`. Es un dato personal sensible (Ley 1581 de 2012) que crece rápido.
- VERIFIED: el efectivo del domiciliario va en `cash_movements` (saldo en `v_courier_cash_balances`)
  y en `cash_deposits` (lo que entrega). El tope sale de `businesses.max_courier_cash`.

## Decision

1. **Se puede devolver un pedido despachado a la tienda, y queda el rastro.** Una migración permite
   `dispatched` → `ready` solo en ese caso: se cierra la asignación del domiciliario (`ended_at`), se
   registra un evento `returned_to_store` con el motivo, y otro domiciliario puede tomarlo con una
   asignación nueva.
2. **Las posiciones GPS se guardan 90 días.** Una tarea programada diaria borra las más viejas. La
   ruta trazada de cada pedido entregado (`route_polyline`) se conserva en su entrega.
3. **El efectivo sigue las reglas de hoy, con kardex.** El cobro, la entrega a la tienda y el tope
   `max_courier_cash` funcionan igual. El saldo de cada domiciliario se calcula de sus movimientos.

## Consequences and risks

- `delivery_assignments` deja ver quién llevó cada pedido y cuándo, incluso si hubo cambio.
- Borrar posiciones viejas es irreversible. Los reclamos de más de 90 días se resuelven con la ruta
  del pedido y los eventos.

### Hechos que salieron al implementarlo (aprobados por el dueño el 2026-12-02)

Son cosas que el esquema obligó a resolver o que el ADR no decía. **Ninguna está aprobada todavía**: se
revisan en el PR del módulo 3.6. Cada una dice qué se hizo y la alternativa.

1. **La guarda de la devolución** (migración 000015,
   [MR-20261202_013](../migraciones/MR-20261202_013-devolver-el-pedido-a-la-tienda.md)). `dispatched` →
   `ready` pasa solo si no queda asignación viva, la última terminó con `end_reason = returned_to_store`
   y tiene su evento `returned_to_store` (motivo en `notes`), y `dispatched_at` vuelve a nulo. El evento
   nuevo entra al CHECK de `delivery_events`. Alternativa: dejar la transición abierta y confiar en el
   código.
2. **Después de «Llegué» ya no se suelta.** La V3 solo devuelve lo `dispatched` (§1); en la puerta, lo que
   no se entrega es una novedad (estado 6). Hoy se podía soltar todo el estado 3. Responde 422 con «Ya
   llegaste con este pedido: si no lo puedes entregar, reporta una novedad». Alternativa: permitir también
   `arrived` → `ready` en la guarda.
3. **El PIN del segundo viaje es el mismo.** Es derivado de la venta (ADR-005 §3). Mientras el pedido está
   de vuelta en la tienda se borra la huella y el vecino no ve PIN; al despachar otra vez se emite de nuevo
   con cero intentos. El primer domiciliario nunca lo supo (lo dice el vecino en la puerta). Alternativa:
   meter el número de viaje en el HMAC (cambia `PinDeEntrega`).
4. **Eventos de cada viaje.** La tienda que despacha escribe `assigned` y `picked_up` (lo entrega en la
   mano); el domiciliario que lo toma de su lista escribe además `accepted`. La asignación del pedido
   entregado o fallido queda abierta (solo se cierra al devolverlo o al cancelar), como en 3.4.
5. **Pruebas de entrega.** Al entregar va una `pin_verified` (o `manual` si no hubo PIN) y una `photo` por
   cada foto subida antes; la foto que llega después se cuelga del mismo evento `delivered`. En la práctica
   siempre es `pin_verified`: solo el domiciliario asignado marca la entrega.
6. **Canales del depósito.** `cash_deposits.channel` no tiene CHECK en la V3: la consignación a la
   plataforma es `bank_deposit` (el valor por defecto) y lo entregado en el mostrador `store_counter`. La
   API sigue diciendo `consignacion`/`mostrador` y `pendiente`/`confirmada`/`rechazada`. Alternativa: un
   CHECK con esos dos valores en una migración.
7. **Confirmar un depósito escribe primero el depósito y después el apunte.** `guard_courier_cash_movement`
   solo acepta el movimiento `deposit` de un depósito ya `confirmed`; los dos van en la misma transacción.
8. **El borrado de 90 días ya existía** (`ubicaciones:podar`, diario a las 4:00 de Bogotá, ya programado y
   con su marca en `platform_settings`); solo cambió la tabla. El runtime ya tenía `DELETE` sobre
   `courier_location_history` (migración 000002 da `DELETE` sobre todo `app`), así que **no hizo falta
   migración de permisos**.
9. **La ruta vive en la entrega** y se guarda solo mientras la entrega está abierta (se traza al despachar,
   en la cola). Pedirla de un pedido ya cerrado sin ruta la traza y la devuelve sin guardarla.
10. **La torre lee `v_courier_current_locations`** en una consulta para toda la flota (antes una por moto);
    la ventana de 12 horas y `hace_minutos` siguen igual. La vista ignora las filas sin coordenadas.
11. **La reseña del domiciliario no se ata a la venta.** `courier_reviews` no tiene `sale_id` y la app no
    manda el pedido al calificar, así que `has_review` sigue en 0 (hecho 11 de ADR-005). Atarla pide una
    migración (`sale_id` con FK) y que la app mande el pedido. Recomendación: dejarlo para cuando la app lo
    pida.
12. **Quitar un domiciliario de la tienda deja el vínculo en 0**, no lo borra: las asignaciones viejas lo
    referencian (FK `RESTRICT`). El canal en vivo `business.{id}` ahora solo admite al domiciliario con el
    vínculo activo (antes bastaba cualquier fila, también la de uno ya quitado).
13. **Vocabulario en inglés en la V3, español en la API**: tipos de documento (`licencia` → `license`,
    `cedula` → `identity_document`, `tecnomecanica` → `vehicle_inspection`…), tipos de movimiento
    (`recaudo` → `collection`, `consignacion` → `deposit`, `ajuste` → `adjustment`), tipo y gravedad del
    incidente (`robo` → `theft`, `grave` → `severe`…).
14. **El código para la portería** (`POST /v1/domiciliaries/access-code`) responde 422 «no disponible por el
    momento» hasta conjuntos (3.7): lee las tablas de conjuntos (`PendienteEnV3::CONJUNTOS`).
15. **El rendimiento de la flota** sale de una tabla derivada de la V3 con los nombres de `orderssales`
    (`GeneradorDeReportes::pedidosV3`). El filtro por conjunto (`buyer_complex`) espera a 3.7 y los reportes
    comercial y por negocio del panel, a 3.8.
16. **`media_files.tipo` pasa a `type`** en `MediaService`: arregla en la V3 las subidas de todos los
    módulos (papeles, acuerdo, logos), no solo las de logística.

- Pendiente aprobado para el cierre (3.8): quitarle al rol de la app el permiso de borrar en las
  tablas donde el código nunca borra (dinero, papeles, historiales), probado con su rol.

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`:
  - asignar, recoger, llegar, entregar con prueba y fallar;
  - devolver a la tienda y reasignar;
  - el tope de efectivo y las consignaciones;
  - la ubicación actual y el borrado de lo que pasa de 90 días;
  - la torre de control de la tienda;
  - un domiciliario no ve pedidos de tiendas a las que no está vinculado.
- Recuperación: todo vive en la rama `v3/postgres`.

## Standard exception (if any)

Ninguna.
