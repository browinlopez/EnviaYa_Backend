# ADR-005: Pedidos y ventas en la V3 — una sola venta para la app, el chat y el mostrador

- **Status:** approved
- **Date:** 2026-12-01
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.4 (rama `v3/postgres`)
- **Review date:** al pasar el módulo de pagos (3.5)

## Context

- VERIFIED: hoy existen `orderssales` y `orderssales_detail` para los pedidos de la app y del chat, y
  `ventas_mostrador` y `ventas_mostrador_lineas` para el mostrador. En la V3 todo es `sales` con
  `channel` (`app`, `chat`, `pos`, `web`), más `sale_items`, `sale_fulfillments`, `sale_addresses`,
  `sale_discounts` y `sale_status_history` (este último lo llena un trigger).
- VERIFIED: hoy `orderssales.state` es un número de estado: 1 nuevo, 2 preparando, 3 en camino,
  4 entregado, 5 cancelado y 6 devolviendo. La V3 separa `sales.status` (`draft`, `pending`,
  `confirmed`, `completed`, `cancelled`) de `sale_fulfillments.status` (`pending`, `ready`,
  `dispatched`, `arrived`, `fulfilled`, `failed`, `cancelled`).
- VERIFIED: una venta `pos` exige `cash_register_session_id`. Hoy las tiendas no manejan caja.
- VERIFIED: hoy el PIN de entrega (3 dígitos) se guarda en claro (`pin_entrega`). La V3 solo tiene
  `sale_fulfillments.delivery_pin_hash`.
- VERIFIED: hoy la preorden es un JSON en `messages.content`. La V3 tiene `preorders`,
  `preorder_items` y `preorder_events`.
- ADR-004: el inventario se aparta al pedir y se descuenta al entregar. `sale_items.unit_price` tiene
  2 decimales y la libra necesita 4 (MR-20261201_005).

## Decision

1. **El número de estado (1–6) se calcula** de la venta y de su entrega, y la API lo sigue dando
   igual:

   | Estado | Venta | Entrega |
   |---|---|---|
   | 1 nuevo | `pending` | `pending` |
   | 2 preparando | `confirmed` | `pending` o `ready` |
   | 3 en camino | `confirmed` | `dispatched` o `arrived` |
   | 4 entregado | `completed` | `fulfilled` |
   | 5 cancelado | `cancelled` | — |
   | 6 devolviendo | `confirmed` | `failed` |

   Cambiar el estado escribe en las dos tablas según esta tabla.
2. **Caja automática por tienda.** Cada tienda tiene una caja `Principal`. El turno se abre solo con
   la primera venta de mostrador del día, y el dueño no ve nada nuevo. El arqueo y el cierre van en
   el módulo de caja.
3. **PIN derivado.** El PIN se calcula con HMAC de la clave de la app y el id de la venta. En la base
   solo queda una huella con clave (HMAC, no un SHA simple: con 1.000 PIN posibles un hash sin
   clave se adivina). El vecino lo sigue viendo y quien lea la base no puede entregar pedidos
   ajenos.
4. **Preórdenes en sus tablas.** La preorden y sus líneas van en `preorders` y `preorder_items`, con
   el historial en `preorder_events`. El mensaje del chat solo guarda la referencia y la tarjeta se
   ve igual. El precio pactado se toma de `preorder_items`.
5. **Inventario (ADR-004):** al crear la venta se crea una reserva por línea, al entregar se consume
   con un movimiento `sale` y al cancelar se libera. El pesaje ajusta la línea y la reserva antes de
   entregar. Una venta no se frena por saldo (ver «Standard exception»).
6. `sale_items.unit_price` pasa a 4 decimales con una migración, igual que `business_products.price`.

## Consequences and risks

- `orderSales_id` pasa a `sales.id`. La API conserva `orderSales_id` y los demás nombres de hoy como
  alias.
- El medio de pago deja de estar en la venta: va en `payments`, el módulo 3.5. En este módulo el
  pedido crea su pago pendiente con el medio elegido, para que `methods_id` siga saliendo igual.
  Bold, PSE y QR se conectan en el 3.5.
- La venta completada no se edita: los ajustes después de entregar van por devolución.

### Hechos que salieron al implementarlo (aprobados por el dueño el 2026-12-02)

Son cosas que el esquema obligó a resolver o que el ADR no decía. El dueño las revisó en el PR #37:
la 8 y la 10 cambiaron (ver abajo) y el resto quedó aprobado tal como se implementó.

1. **Aceptado por pesar sigue `pending`** (migración 000009, `sales.accepted_at`,
   [MR-20261201_007](../migraciones/MR-20261201_007-aceptacion-y-direccion-de-la-venta.md)). VERIFIED:
   `guard_sale_child` no deja tocar las líneas de una venta confirmada, y el pesaje (§5) cambia la
   línea después de aceptar. El estado 2 es `confirmed`, o `pending` con `accepted_at`; al terminar de
   pesar se confirma. Lo que no lleva pesaje se confirma al aceptar, como dice la tabla.
   Alternativa: pesar antes de aceptar (cambia la app) o aflojar el trigger.
2. **La copia de la dirección recuerda de qué dirección salió** (`sale_addresses.user_address_id`,
   misma migración) para que la API siga dando `delivery_address.address_id`. FK `RESTRICT`: las
   direcciones se retiran con `status = 0`, no se borran. Alternativa: publicar el id de la copia.
3. **El pesaje no cambia lo cobrado, como hoy.** La línea pasa a la cantidad pesada y su precio por
   unidad se recalcula (4 decimales) para que `line_total` siga siendo lo aceptado (si ningún precio
   cuadra, la cantidad se corre unas milésimas, hasta 10 g, como al pedir: antes el total se movía
   centavos y un pedido ya cobrado con Bold o fiado no se podía entregar); la reserva se suelta
   y se aparta otra vez con el peso real. Por eso, en una línea pesada o pedida por valor, `unit_price`
   de la API es el precio efectivo (lo cobrado ÷ lo entregado), no el de la vitrina. Alternativa: que
   el total suba o baje con el peso (cambia lo que paga el vecino y choca con el pago ya cobrado en
   línea).
4. **`sale_items.requested_by_unit` guarda cómo se pidió** (`cantidad` o `valor`, el `pedido_por` de
   hoy); la palabra `libra` sale de la oferta (`display_unit`). Si la oferta pasa de gramo a libra
   después, sus líneas viejas se leen en libras. Alternativa: una columna nueva con la unidad de la app.
5. **Preórdenes:** en la V3 `confirmed` exige venta (`ck_preorders_confirmed_sale`). La confirmación
   del negocio queda como `pending` con `confirmed_at`; la pagada es `confirmed` con `sale_id`. La
   tarjeta sigue diciendo `pending`, `confirmed`, `paid` y `cancelled`. `preorder_items` no tiene dónde
   guardar foto, nombre de la tienda ni `pedido_por`, así que **el mensaje conserva la tarjeta** y las
   tablas mandan en estado, cantidades, precios y total (se copian a la tarjeta en cada cambio).
   `preorder_items` va en la unidad de la tarjeta (libras, no gramos) con 2 decimales.
   **Corregido el 2026-12-05** (migración 000025,
   [MR-20261205_023](../migraciones/MR-20261205_023-la-preorden-al-peso-guarda-lo-pactado.md)): en una
   línea al peso o por valor el `quantity` de la tarjeta cuenta toques, no peso, y se guardaba como
   cantidad (12.400 en la tabla por 15.200 pactados). Ahora la línea guarda el peso pedido en la unidad
   de la tarjeta (por valor, valor ÷ precio, a milésimas), `requested_by_unit` (`cantidad` o `valor`) y
   `agreed_amount`, la plata pactada, que manda en `v_preorder_totals`, en el total de la fila, en los
   eventos y al pagar (el pago no pasa de lo pactado por producto). La tarjeta sale igual: en esas
   líneas conserva sus toques y su `requested_qty` o `requested_value`. La migración de datos arma las
   líneas con la misma regla.
6. **Entregar escribe lo mínimo de logística y de efectivo** que exige la V3: asignación
   (`delivery_assignments`) y eventos `assigned`, `picked_up`, `arrived`, `delivered`; el pago pasa a
   `succeeded`, y si es efectivo a domicilio, su recaudo en `cash_movements` (`collection`). Sin eso
   el trigger no deja completar la venta.
7. **En la app solo se cobra contra entrega mientras no pasen pagos y fiado.** Bold, PSE y QR
   (`methods_id` 2, 4, 5) esperan el módulo 3.5 y el fiado (7) su módulo: responden 422 «no disponible
   por el momento». El pago pendiente (`payments`) no sale en la clave `payments` del pedido hasta que
   se cobra, como hoy.
8. **Resuelto: el mostrador vende aunque el saldo quede negativo**, como hoy. Lo resuelve la excepción
   de abajo (migración 000010,
   [MR-20261202_008](../migraciones/MR-20261202_008-mostrador-con-saldo-negativo.md)). La venta de
   mostrador descuenta sin apartar; si no había fila de saldo, la crea. El dueño ve el número
   negativo (`amount`, `stock_weight`, `sellable_available`) y «tengo N» lo pone al día.
9. **Caja automática:** si el turno de otro día quedó abierto, la primera venta del día lo cierra con
   un arqueo «sin contar» (`counted = expected`, con nota) y abre otro. El arqueo de verdad es del
   módulo de caja. El QR del mostrador responde 422 hasta el 3.5, y cancelar una venta de mostrador
   responde 409 «ya pagó» (solo se podía cancelar el QR que esperaba pago).
10. **Resuelto: la venta cancelada guarda su motivo y quién la canceló** en `sales.cancellation_reason`
    y `sales.cancelled_by` (migración 000011,
    [MR-20261202_009](../migraciones/MR-20261202_009-motivo-y-autor-de-la-cancelacion.md)). Se escriben
    en todos los caminos (comprador, tienda y devolución de una entrega fallida); la API sigue
    respondiendo el motivo igual que hoy.
11. **Resuelto: `has_review` dice si el pedido ya tiene reseña.** `business_reviews.sale_id` y
    `courier_reviews.sale_id` (migración 000030,
    [MR-20261215_030](../migraciones/MR-20261215_030-la-resena-recuerda-su-pedido.md)), con un índice
    único parcial: una reseña de la tienda y una del domiciliario por pedido; la segunda responde 409.
12. **Soltar un pedido en camino no se puede**: `guard_fulfillment` no deja volver de `dispatched` a
    `ready`. Responde 422 hasta que lo decida logística (3.6).
13. **La reserva vence a las 48 horas** (hecho 13 de ADR-004, confirmado); la de un programado vence un
    día después de su hora. Si al entregar la reserva ya venció, se marca `expired` y se aparta otra
    vez antes de descontar.
14. **Cupones y promociones no rebajan en la V3** hasta mercadeo: el código se ignora y la cotización
    lo muestra en cero. `sale_discounts` se llena solo cuando hay descuento.
15. **El domiciliario tiene que estar vinculado a la tienda** (`business_couriers` activo) para
    despacharle: 422 `no_vinculado`. Papeles y tope de efectivo se revisan cuando pase logística.
16. **Fechas:** `sale_date` es `created_at`; `delivery_date` es `fulfilled_at`, o la hora programada
    de un programado; `pickup_time` es la hora programada de una recogida. Los cancelados cuentan por
    `cancelled_at` (antes `updated_at`). **La recogida con hora también es un programado** (regla del
    dueño del 2026-12-04): `is_scheduled` sale `true`, `delivery_date` trae la misma hora que
    `pickup_time` (como en `Devs`) y recibe los recordatorios de 30 y 15 minutos. La app solo manda
    `pickup_time` cuando el cliente programa.
17. **«Paga con» menos del total no se guarda** (`ck_payments_amounts` pide `cash_tendered >= amount`).

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`:
  - cotización y creación de pedido, con idempotencia;
  - el estado 1–6 en cada paso;
  - reserva, consumo y liberación del inventario;
  - el pesaje;
  - la cancelación;
  - el PIN derivado;
  - la venta de mostrador con caja automática;
  - la preorden del chat de punta a punta, con el precio pactado;
  - el aislamiento entre tiendas.
- Recuperación: todo vive en la rama `v3/postgres`.

## Standard exception (if any)

**Regla que se exceptúa:** el saldo de inventario no baja de cero ni se aparta más de lo que hay
(`ck_inventory_stocks_balance`: `on_hand >= 0 AND reserved <= on_hand`; `apply_inventory_movement`
rechaza una salida que deja `on_hand < reserved`; `apply_inventory_reservation` no aparta más de
`on_hand - reserved`).

- **Aprobada por:** el dueño del producto, 2026-12-02 (revisión del PR #37), en dos pasos:
  - el mostrador: «se puede vender aun con inventario negativo porque no todos los dueños van a
    actualizar su inventario» (migración 000010,
    [MR-20261202_008](../migraciones/MR-20261202_008-mostrador-con-saldo-negativo.md));
  - la app y el chat: «como hoy: la app también puede quedar en negativo» (migración 000012,
    [MR-20261202_010](../migraciones/MR-20261202_010-pedido-de-la-app-con-saldo-negativo.md)).
    VERIFIED en MySQL: `ExistenciasDelPedido` resta sin mirar y el saldo puede quedar negativo; nada
    rechaza el pedido ni la aceptación por saldo.
- **Alcance:** una venta nunca se frena por saldo. El movimiento `sale` del mostrador (`pos`, sin
  reserva) y la reserva de un pedido de la app o del chat no exigen saldo; tampoco el consumo de una
  reserva ya hecha ni una entrada (`quantity_delta >= 0`), que solo importan cuando el saldo ya quedó
  por debajo. Una oferta sin fila de saldo la estrena con la venta; un lote vencido no se aparta y la
  venta sale del saldo suelto. Si el lote apartado se vence entre el pedido y la entrega, al entregar
  esa reserva se suelta y se aparta otra vez sin el lote (revisión del 2026-12-04): la entrega no se
  frena por «Cannot sell expired lot».
- **Lo que sigue igual:** `reserved >= 0`; una reserva no pasa de su línea ni de su vencimiento; un
  ajuste o una salida que no sea venta no baja de lo apartado ni de cero; unidades enteras en lo que
  va por unidad.
- **Cómo se ve:** lo vendible negativo sale tal cual en `amount`/`stock_weight` y en
  `v_inventory_availability`; es la señal de «actualiza tu inventario». «Tengo N» lo pone en N con una
  entrada.
- **Pruebas:** `integridad.sql` (la app aparta de más, apartar más que la línea se rechaza, el
  mostrador deja el saldo en negativo, un ajuste de salida desde negativo se rechaza),
  `tests/V3/Ventas/MostradorTest`, `tests/V3/Ventas/CancelacionYExistenciasTest` y
  `tests/V3/Catalogo/InventarioTest`.
- **Revisión:** al pasar el módulo de compras (recepciones) o si el dueño pide alertas de saldo.
