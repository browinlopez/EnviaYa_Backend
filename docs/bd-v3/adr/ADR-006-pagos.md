# ADR-006: Pagos en la V3 — intento, transacción, pago y devolución por separado

- **Status:** approved
- **Date:** 2026-12-02
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.5 (rama `v3/postgres`)
- **Review date:** al pasar el módulo de logística (3.6)

## Context

- VERIFIED: hoy `payments` mezcla en una fila el intento con Bold, el resultado, el estado
  (`payment_status`/`status`), la devolución (`refund_*`) y el QR (`qr_payload`). En la V3 eso se
  separa en `payment_intents` (se abre el cobro), `payment_transactions` (lo que responde el
  proveedor), `payments` (lo cobrado de verdad), `payment_events` (avisos del proveedor) y
  `payment_refunds` (devoluciones con tope acumulado).
- VERIFIED: en la V3 un pago solo cuenta como plata recibida en `succeeded` y con `paid_at`. Los
  triggers `guard_payment` y `guard_payment_refund` lo hacen cumplir.
- VERIFIED: hoy el fiado vive en `store_credits` y `store_credit_movements`. En la V3 el saldo se
  calcula de los movimientos (`v_store_credit_balances`) y un trigger impide pasarse del cupo.

## Decision

1. **Efectivo contra entrega:** el pago nace `pending` con el pedido. Pasa a `succeeded` al
   confirmar la entrega con el efectivo recibido, y se cancela si el pedido se cancela.
2. **Bold (tarjeta, PSE, QR):** cada intento queda en `payment_intents`. Cuando llega un aviso de
   Bold se guarda en `payment_events` y se valida su firma. Antes de marcar el pago `succeeded` se
   consulta a Bold el estado real. Un aviso repetido o falso no paga dos veces: hay unicidad por
   proveedor y referencia, y clave de idempotencia.
3. **Devoluciones como hoy, solo totales**, guardadas en `payment_refunds`. Las devoluciones
   parciales quedan listas en el esquema, sin activarlas.
4. **Fiado (medio 7):** el pago queda `succeeded` al crear el pedido y además se registra un cargo en
   `store_credit_movements`. El trigger impide pasarse del cupo. Los abonos son movimientos con
   signo contrario.

## Consequences and risks

- `payments_id` pasa a `payments.id`. La API conserva los nombres de hoy (`payment_status`,
  `status`, `redirect_url`, `qr_payload`…) como alias de las tablas nuevas.
- Los reportes que sumaban pagos `pending` como ingreso cambian: solo cuenta lo `succeeded`.

### Hechos que salieron al implementarlo (aprobados por el dueño el 2026-12-02)

Son cosas que el esquema obligó a resolver o que el ADR no decía. El dueño las revisó en el PR #40 y
quedaron aprobadas tal como se implementaron; la 8 es **temporal hasta finanzas (3.8)**.

1. **Cobrar el fiado y lo confirmado por Bold con la venta todavía abierta** (migración 000013,
   [MR-20261202_011](../migraciones/MR-20261202_011-captura-en-linea-y-fiado-con-la-venta-abierta.md)).
   VERIFIED: `guard_payment` solo capturaba con la venta `confirmed`, y la venta de la app se confirma al
   aceptar o al pesar. Sin el cambio, §2 y §4 eran imposibles. Ahora se captura con la venta en `draft`
   o `pending` solo si el medio es fiado o si la pasarela ya confirmó la transacción (y por el mismo
   monto). El efectivo sigue cobrándose al entregar. Alternativa: capturar todo al aceptar el pedido (el
   fiado no frenaría el pedido por cupo hasta que la tienda acepte).
2. **Cancelar no espera a Bold** (migración 000014,
   [MR-20261202_012](../migraciones/MR-20261202_012-cancelar-con-la-devolucion-en-curso.md)). VERIFIED:
   la V3 no dejaba cancelar hasta que la devolución estuviera hecha, ni tocar una devolución de una
   venta ya cancelada. Hoy se cancela al instante y la devolución se pide después. Ahora la devolución
   total se aparta (`pending`) antes de cancelar y se confirma o rechaza después; una devolución nueva
   sobre una venta cancelada sigue prohibida. Alternativa: que la venta quede «devolviendo» hasta que
   Bold confirme (cambia lo que ven la app y la tienda).
3. **El pedido con pasarela nace escondido como `draft`** (antes `payment_state = pending_online`). No
   sale en ninguna lista ni suena en la tienda hasta que Bold confirma; entonces pasa a `pending` y se
   anuncia. Si Bold lo rechaza, el pago queda `failed`, se suelta lo apartado y la venta se queda en
   `draft` (escondida, como hoy). Alternativa: cancelarla (saldría en el historial del vecino como
   cancelada).
4. **Un pago por intento.** VERIFIED: `payments.payment_intent_id` no se puede cambiar después de crear
   el pago, así que cada intento con Bold crea su propio pago pendiente (clave `intento:<id>`); el
   efectivo y el fiado usan `pedido:<id>`. Unicidad: `(provider, provider_reference)` en el intento,
   `(provider, provider_payment_id)` en el pago y `(provider, notification_id)` en los avisos.
5. **Lo que dice el aviso no cobra; cobra la consulta.** Cada aviso con firma válida se guarda en
   `payment_events`; luego se consulta a Bold (`GET /v1/payment/{referencia}`) y solo `APPROVED` con el
   monto del pedido captura. Si Bold no contesta se responde 503 y el aviso queda sin procesar: el
   reintento de Bold lo retoma (un aviso ya procesado se descarta). Si Bold cobra un pago que ya estaba
   cancelado, o por otro monto, no se captura: queda anotado en `processing_error` para devolverlo a mano.
6. **Tipo de devolución sin columna.** `payment_refunds` no dice si fue anulación o reembolso: la
   anulación del mismo día se guarda con `provider_refund_id = void:<transacción>` (sale `anulada`), el
   reembolso con el id que da Bold (`solicitada` hasta confirmarse, luego `devuelta`), y QR/PSE quedan
   `pending` sin id (`manual`). Alternativa: una columna `kind` con migración. El reembolso
   `solicitada` se cierra solo (revisión del 2026-12-04): `pagos:consultar-devoluciones`, cada 30
   minutos, pregunta a Bold (`GET /v1/payment/refund/{transacción}`); `APPROVED` lo deja `succeeded`
   (`devuelta`) y `REJECTED` lo deja `failed` (`rechazada`, que el panel reintenta). «Reintentar» en el
   panel sobre uno solicitado hace la misma consulta en vez de negarse, y bloquea la fila de la
   devolución para que dos clics no le pidan el reembolso dos veces a Bold. Además, `BOLD_ENTORNO`
   falla cerrado: sin la variable, vacía o mal escrita es `produccion`; el sandbox solo con `prueba`.
7. **El QR del mostrador no toca el kardex hasta que se paga.** La venta `pos` queda `pending` con su
   pago pendiente; al confirmarse se confirma, descuenta, cobra con la comisión (`gateway_fee`,
   `operacion.comision_qr`) y se cierra. Cancelar el QR que nadie pagó cancela la venta sin mover el
   inventario. Hoy se descontaba al mostrar el QR y se devolvía si no pagaban. Alternativa: descontar al
   mostrar el QR y registrar una entrada al cancelar.
8. **Fiado: la deuda de la tienda con la plataforma no se mira hasta finanzas (3.8)** — aprobado como
   **temporal**: se vuelve a encender al pasar 3.8 (`PendienteEnV3::FINANZAS`). El freno «una tienda en
   rojo no fía» lee las liquidaciones (`settlements`), que son de 3.8: mientras tanto cuenta como cero y
   una tienda con deuda podría seguir fiando. Lo demás sigue igual (solo afiliados, tope de la
   tienda, cupo del cliente, ahora también en el trigger). El pedido a crédito sigue diciendo
   `payment_state = store_credit`; los movimientos se guardan en inglés (`charge`, `repayment`,
   `reversal`) y la API sigue diciendo `consumo`, `abono`, `reverso`. El comprobante del abono se guarda al
   crear el movimiento (la V3 no deja editarlo).
9. **El sondeo del pago es solo del comprador, de su tienda o del equipo** (`GET /v1/payment/status` y
   `GET /v1/bold/status/{ref}`); los demás reciben 404. Hoy cualquiera con sesión podía consultar
   cualquier referencia y disparar la confirmación.
10. **Al entregar solo se cobra el efectivo.** Si al entregar queda un pago en línea sin confirmar, la
    entrega responde 422 en vez de darlo por cobrado.
11. **Detalles de forma:** la clave `payments` del pedido trae `status` con el vocabulario de antes
    (`approved`, `rejected`, `running`), `payment_status` 0/1, `payment_date` (= `paid_at`),
    `redirect_url`, `qr_payload` y `qr_expires_at` (de la respuesta de Bold guardada en la transacción) y
    `refund_status`. La lista de medios sale igual que hoy (`methods_id`, `name`, `state` y `forms` con su
    `pivot`; sin `logo`, que producción tampoco tiene), con forma congelada; `payment_method_forms`
    trae en la semilla las diez parejas de producción. El intento guarda en `payload` solo
    referencia, monto y descripción, sin datos del comprador.
12. **El intento fallido no gasta el cupón ni la promoción** (regla del dueño del 2026-12-04, «no contar los
    intentos fallidos»; migración 000023,
    [MR-20261204_021](../migraciones/MR-20261204_021-el-cobro-fallido-no-gasta-el-cupon.md)). Una fila de
    `sale_discounts` cuenta como uso si su venta está `pending`, `confirmed` o `completed`, o si está en
    `draft` con un pago `succeeded` o con un pago `pending` de menos de 60 minutos (el cobro en línea que
    todavía espera a Bold aparta el uso, así dos pedidos a la vez no pasan el tope; pasada la hora deja de
    apartarlo, para que un QR o un PSE que nadie paga no agote la promoción). No cuentan la venta
    `cancelled` ni el `draft` cuyos pagos fallaron (Bold no abrió el cobro o lo rechazó). Riesgo aceptado:
    si Bold aprueba después de la hora y otro ya tomó el último uso, el tope se pasa en uno. Un barrido
    futuro que cancele los borradores viejos es compatible: lo `cancelled` ya no cuenta. La misma regla vale para el tope total y el de cada
    persona, en `guard_sale_discount`, en `v_coupon_usage` y en la app
    (`DescuentoDeLaVenta::soloLasQueCuentan`: usos del cupón y de la promoción, el tope por persona y los
    canjes del tablero de mercadeo). Alternativa descartada: cancelar el borrador fallido (saldría en el
    historial del vecino).
13. **Los totales van en pesos enteros** (revisión del 2026-12-04). VERIFIED: Bold cobra
    `total_amount` entero y la captura compara al centavo; una línea pesada (12.990/kg × 0,375 kg =
    4.871,25), un cupón de porcentaje o un `requested_value` con decimales dejaban el pedido escondido
    en `draft` con el cobro hecho. Ahora se redondea al peso cada línea (`importeDeLinea`, también en
    el mostrador), cada descuento (cupón y promoción) y la tarifa de domicilio, así que lo guardado,
    lo cobrado y lo que muestra la app (que ya redondeaba al peso) son lo mismo. La línea pesada
    cuadra su `line_total` moviendo el precio de 4 decimales y, si hace falta, la cantidad unas
    milésimas (hasta 10 g en gramos). La consulta a Bold sin monto, con otro monto o con otra moneda
    no captura: queda en `processing_error` para revisarla a mano.
14. **Los cobros en línea abandonados se vencen y quedan escondidos** (revisión del 2026-12-04;
    regla del dueño del mismo día, «que no salga cancelado en el historial»). VERIFIED: nada soltaba
    lo apartado de un QR, PSE o tarjeta que nadie pagó (solo al entregar), y un QR del mostrador de
    ayer esperando el pago hacía fallar con 500 la primera venta de mostrador del día
    (`guard_cash_session`). `pagos:vencer-cobros`, cada 5 minutos, toma los pagos `pending` con
    intento abiertos hace más de 60 minutos (el plazo del hecho 12; el QR de Bold vence en 10) de un
    pedido en `draft` o de un QR del mostrador, y le pregunta a Bold: `APPROVED` captura por el camino
    de siempre; cualquier otro estado (o 404) se cierra **como el rechazo inmediato del hecho 3**: el
    pago queda `failed`, se suelta lo apartado, el cupón deja de contar (hecho 12) y la venta se queda
    en `draft`, escondida para el vecino y para la tienda. El QR del mostrador sí se cancela (motivo
    «No se pagó con QR»): no sale en el historial de nadie y la caja necesita cerrarlo. Si Bold no
    contesta se reintenta en la siguiente vuelta. La caja automática hace lo mismo con los QR del turno
    de ayer antes de cerrarlo y, si aun así no puede cerrarlo, vende en ese turno en vez de fallar. Si
    Bold aprueba después de vencido, se marca como cobro sin capturar (hecho 15).
15. **Un corte con Bold no es un rechazo, y el cobro sin capturar se ve en el panel** (revisión del
    2026-12-04). VERIFIED: si la llamada que cobra se cortaba por tiempo, el pedido se soltaba como
    rechazado aunque Bold sí hubiera cobrado la tarjeta. Ahora solo lo suelta una respuesta de Bold
    que diga que no (4xx o 500); un corte de red o un 502/503/504 deja el pago `pending` y el pedido
    escondido, la app recibe 503 (`reason = cobro_sin_confirmar`) y lo resuelven el aviso o el barrido
    del hecho 14. El QR del mostrador cortado sí se cancela al momento: un QR que no llegó a la
    pantalla nadie lo pudo pagar. Lo que Bold cobró y no se pudo capturar (tarde, sobre un pago ya
    cerrado o por otro monto), venga del aviso, del sondeo o del barrido, queda en `payment_events`
    (`processing_error` empieza por «Cobro que no se pudo capturar») y sale en `GET
    /v1/admin/payments` con `cobro_sin_capturar = true` y su motivo, aunque la venta siga en `draft`;
    `status_group=sin_capturar` filtra solo esos. Campos nuevos y opcionales: la forma de antes no
    cambia.
16. **Un pedido de $0 con tarjeta, PSE o QR nace como cualquier pedido** (revisión del 2026-12-04).
    VERIFIED: la recogida con un cupón del 100 % quedaba en `draft` sin pago para siempre (no hay cobro
    de $0 en Bold y `payments.amount > 0`). Ahora nace `pending`, sin intento ni pago, como el efectivo
    de $0, y suena en la tienda. Alternativa descartada: rechazar el medio en línea (obliga al vecino a
    cambiarlo por algo que no va a pagar).
17. **El cobro sin capturar se resuelve desde el panel** (decisión del dueño del 2026-12-05). «Cobros sin
    pedido» lista lo del hecho 15 que falta resolver y ofrece tres salidas, cada una con quién, cuándo y
    nota en `unmatched_capture_resolutions` (una por intento, inmutable; migración 000027,
    [MR-20261205_027](../migraciones/MR-20261205_027-cobro-sin-pedido-y-cuadre-con-bold.md)):
    - **Devolver:** solo tarjeta, por Bold (anula el mismo día antes de las 9 p. m.; si no, pide el
      reembolso). No usa `payment_refunds`: ese pago no quedó cobrado y `guard_payment_refund` exige un pago
      `succeeded`. Si Bold no contesta, sigue pendiente. QR y PSE se devuelven desde el panel de Bold y se
      descartan con la nota.
    - **Asignar:** solo a un pedido en `draft` del mismo comprador y la misma tienda, por el mismo monto y
      moneda, sin otro pago pendiente ni cobrado. Se aparta otra vez el inventario (sin existencias no se
      asigna) y se crean intento, transacción y pago nuevos ya cobrados (referencia `…-asignado`, con
      `payload.asignado_de`): lo del cobro vencido es historia y los triggers no dejan reabrirlo. La venta
      pasa a `pending` y suena en la tienda.
    - **Descartar:** sin mover plata, con nota obligatoria (p. ej. «devuelto por fuera»).
    El mismo botón dos veces devuelve lo de la primera vez; otro botón sobre lo ya resuelto responde 409.
    `GET /v1/admin/payments` trae `captura_resolucion`, `captura_nota`, `captura_resuelta_at` y
    `captura_resuelta_por`; `status_group=sin_capturar_resueltos` lista lo resuelto. Las tres rutas
    (`POST /v1/admin/payments/{id}/sin-capturar/{devolver|asignar|descartar}`) piden `pagos` con nivel gestor.
18. **El QR de la puerta abandonado vence solo** (revisión del 2026-12-20). VERIFIED: el QR de Bold vence a
    los 10 minutos (`next_actions.expires_at` en nanosegundos, medido en el sandbox) y nada cerraba el que el
    domiciliario dejaba en pantalla: la entrega quedaba trabada hasta volver a efectivo a mano. El barrido
    del hecho 14 toma también los pagos QR `pending` con referencia `DOM-` de un pedido `confirmed` cuyo QR
    venció hace más de 2 minutos, y le pregunta a Bold: `APPROVED` captura; `REJECTED`/`EXPIRED`/404 es el
    rechazo de siempre (vuelve a efectivo); si sigue «en curso», se cierra igual (`failed`, intento
    `expired`) con el pago bloqueado y el pedido vuelve a efectivo por cobrar con su «paga con». En todos
    los casos sale `OrderStatusUpdated` al tablero y al pedido. Si Bold no contesta, se reintenta en la
    vuelta siguiente. Un aprobado que llegue después es el cobro sin capturar del hecho 15: no se cobra
    dos veces y el administrador lo devuelve desde Bold y lo descarta con la nota (hecho 17).
19. **La comisión de Bold se estima y se congela en cada pago** (revisión del 2026-12-20). VERIFIED: ni
    `GET /v1/payment/{referencia}` ni el aviso traen comisión o neto (consulta real al sandbox y
    developers.bold.co/webhook). Se estima con la tarifa de Ajustes → «Comisión de Bold (estimada)»
    (porcentaje + fijo por medio, más IVA opcional; el QR arranca en el 2,89 % de antes) y se guarda en
    `payments.gateway_fee` al capturar (los triggers no dejan tocarla después). La tienda solo la asume en
    el QR del mostrador, como antes; en los pedidos la asume la plataforma. `GET /v1/admin/payments` trae
    `gateway_fee`, `gateway_fee_estimada` y `summary.comisionBold`.

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`:
  - efectivo: pendiente al pedir, pagado al entregar y cancelado si se cancela el pedido;
  - Bold con aviso firmado, aviso con firma mala, aviso repetido y consulta que contradice el aviso;
  - PSE y QR;
  - devolución total sin pasarse;
  - fiado con su tope;
  - una tienda no ve los pagos de otra.
- El proveedor se simula con dobles (`Http::fake`), nunca se llama a Bold de verdad.
- Recuperación: todo vive en la rama `v3/postgres`.

## Standard exception (if any)

Ninguna.
