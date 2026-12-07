# ADR-009: Finanzas y caja en la V3 — cortes y giros por separado, contabilidad lista y sin usar

- **Status:** approved
- **Date:** 2026-12-02
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.8 (rama `v3/postgres`), el último antes del corte
- **Review date:** antes del corte a Devs

## Context

- VERIFIED: hoy las liquidaciones (`settlements`, `settlement_items`) marcan el pago dentro del mismo
  corte (`paid_at`). En la V3 el corte se aprueba y cada giro va aparte en `payouts`, con un tope
  acumulado (`guard_payout`, `v_settlement_payouts`).
- VERIFIED: la V3 trae contabilidad de doble partida (`ledger_accounts`, `ledger_transactions`,
  `ledger_entries`, `v_ledger_balances`) y conciliación (`reconciliations`). La guía exige que el plan
  de cuentas lo apruebe un contador. Hoy no hay nada parecido.
- VERIFIED (ADR-005 y ADR-007): la caja de cada tienda se abre sola con la primera venta de
  mostrador del día, y el turno de ayer se cierra solo sin contar la plata.
- ADR-006: el fiado no revisa la deuda de la tienda con la plataforma hasta este módulo.
- ADR-007: falta quitarle al rol de la app el permiso de borrar donde el código nunca borra.

## Decision

1. **Contabilidad lista pero sin usar.** Las tablas del ledger quedan como están. No se generan
   asientos hasta que un contador apruebe el plan de cuentas; entonces se conectan desde ventas,
   pagos y liquidaciones.
2. **Corte y giro por separado.** El panel aprueba el corte (`settlements`, con sus ventas en
   `settlement_items`) y después registra cada giro (`payouts`) con su referencia, por transferencia
   o Nequi, hasta el tope. La API del panel muestra lo pagado y lo pendiente
   (`v_settlement_payouts`).
3. **Arqueo opcional en la app del dueño.** Se agrega un botón «Cerrar caja»: muestra cuánto debería
   haber (`v_cash_session_balances`), el dueño escribe cuánto contó y se guarda la diferencia en
   `cash_register_closures`. Si no lo usa, el turno se sigue cerrando solo (ADR-005). El backend va
   en este módulo; la pantalla, en un PR de la app.
4. **El fiado vuelve a revisar la deuda de la tienda** con las liquidaciones, como hoy (cierra el
   temporal del ADR-006).
5. **Se endurecen los permisos del rol de la app.** Se le quita `DELETE` en las tablas donde el
   código nunca borra (dinero, papeles, historiales), y se prueba con su rol en `integridad.sql`.

## Consequences and risks

- La pantalla de liquidaciones del panel cambia: aprobar y registrar el giro son dos pasos.
- Los reportes financieros, del inversionista y comerciales se leen de las vistas V3.

### Hechos que salieron al implementarlo (aprobados por el dueño el 2026-12-03)

> Aprobado por el dueño el 2026-12-03 tal como se implementó. Cada punto conserva su alternativa.

**Cortes y giros (§2)**

1. **El panel sigue viendo los estados 0–3 de antes**, calculados: `draft` → 0; `approved` con saldo → 1;
   `approved` con giros que cubren el neto → 2 («pagada»); `cancelled` → 3. Un corte en rojo aprobado se
   queda en 1 (no hay nada que girar). La respuesta agrega `paid`, `outstanding` y `payouts`.
2. **Endpoint nuevo `POST /v1/admin/settlements/{id}/payouts`** (`amount`, `reference`, `channel`
   `transferencia`|`nequi`; `Idempotency-Key`). El giro nace `paid` con `paid_at`. Una referencia repetida en
   el mismo canal responde 422 (`uq_payouts_provider_reference`). Compatibilidad: `PUT` con `state = 2` y
   `payment_reference` gira de una vez todo lo pendiente, así el panel de hoy sigue funcionando.
3. **Un corte aprobado ya no se anula** (la V3 lo hace inmutable): responde 422 «corrige la diferencia en el
   siguiente corte». Antes se podía anular. Alternativa: una migración que permita cancelar un aprobado sin
   giros.
4. **Borrar un borrador lo anula**: se borran sus renglones (lo exige `guard_settlement`), se sueltan sus
   ventas y lo entregado en el mostrador, y el corte queda visible como anulado (3). Antes desaparecía.
   Alternativa: esconder los anulados del listado. **Corregido el 2026-12-04**
   ([MR-20261204_022](../migraciones/MR-20261204_022-no-se-anula-el-corte-del-que-parte-otro.md)): no se
   anula el borrador que otro corte vivo arrastró ni, del domiciliario, el anterior al último con saldo
   (422 y `guard_settlement`); se anula primero el más nuevo. Antes la tienda pagaba su rojo dos veces o
   el efectivo del domiciliario quedaba sin cobrar.
5. **Lo entregado en el mostrador viaja dentro de `carried_in`.** `guard_settlement` exige
   neto = renglones + arrastre; la API lo vuelve a separar (`counter_cash` y `carried_in` como antes).
   Alternativa: una columna `counter_cash` incluida en el guard (migración).
6. **Lo cobrado con QR en el mostrador entra como renglón** (venta `pos`, neto = total − `gateway_fee`).
   `orders_count`, `gross` y los demás totales siguen contando solo pedidos; `counter_qr` suma esos renglones.
7. **Ventas que entran al corte:** `completed` con un pago `succeeded`, por la fecha de la venta
   (`created_at`, el `sale_date` de antes). Una venta no puede estar en dos cortes del mismo tipo
   (`uq_settlement_items_order_type`). El del domiciliario exige el evento `delivered` de una asignación
   suya. **Corregido el 2026-12-03** ([MR-20261203_018](../migraciones/MR-20261203_018-saldo-de-efectivo-en-el-corte.md)): restaba
   todo el efectivo recaudado sin mirar lo consignado ni lo entregado en el mostrador, y se lo cobraba dos veces.
   Ahora el renglón paga la comisión y el corte cobra el cambio del saldo del libro desde su corte anterior
   (`cash_charged`, dentro de `carried_in`), y arrastra el rojo como el de la tienda.
8. **Las notas solo se editan en borrador** (aprobado = inmutable).

**Fiado (§4) y caja (§3)**

9. **La deuda de la tienda vuelve:** el corte `business` en rojo, no anulado (también en borrador, como hoy)
   y que ningún corte vivo arrastró. Se quitó la guarda temporal de ADR-006 hecho 8.
10. **Arqueo: `GET /v1/negocio/caja` y `POST /v1/negocio/caja/cerrar`** (`contado`, `notas`;
    `Idempotency-Key`). Lo esperado es base + movimientos en efectivo del turno; solo las ventas en efectivo
    mueven la caja. Con un QR esperando el pago no se puede cerrar (422). El cierre automático guarda una
    nota fija y por eso `ultimo_cierre.contada` dice si alguien contó.

**Permisos (§5)**

11. **44 tablas conservan `DELETE`** (lista y motivo en
    [MR-20261203_016](../migraciones/MR-20261203_016-borrar-solo-donde-la-app-borra.md)). Se quedan porque el
    código borra en ellas: entre otras `courier_documents` (el panel SST borra un documento), las reseñas
    (moderación), los gastos (hecho 25) y lo de mercadeo que nada cita (hecho 34). Alternativa: retirar en
    vez de borrar también ahí y quitar el permiso.
12. **La auditoría se conserva dos años** (aprobado por el dueño el 2026-12-05). `audit.audits` sigue
    inmutable para todos salvo la poda: `audit.prune_audits(batch_size)`, `SECURITY DEFINER` del migrador,
    borra en tandas solo filas de más de dos años (plazo fijo en la función y en el trigger
    `trg_audits_immutable`, que ahora usa `audit.guard_audits()`); el runtime solo tiene `EXECUTE` sobre
    ella y sigue sin `DELETE`. `auditoria:podar` (día 1 de cada mes, 04:00) la llama hasta que no queda
    nada; en MySQL sigue borrando a los 24 meses. El dinero (ventas, pagos, cortes, giros, caja) nunca se
    poda. [MR-20261205_024](../migraciones/MR-20261205_024-poda-de-la-auditoria-a-dos-anos.md).
    Alternativa: partición mensual con `DROP` de la vieja si el volumen lo pide. `torre:simular --limpiar`
    (solo local) borra con el migrador.

**Panel**

13. **Devoluciones desde el panel (nuevo):** `POST /v1/admin/payments/refunds/{id}/reintentar` (tarjeta
    `pending` sin id porque Bold no contestó, o `failed` de una venta viva: se crea otra con clave
    `reintento:<id>`) y `POST /v1/admin/payments/refunds/{id}/hecha` (`reference`): la devolución manual (QR,
    PSE o hecha en el panel de Bold) pasa a `succeeded` con `provider_refund_id = manual:<soporte>`. La lista
    de pagos agrega `refund_id` y `refund_status`.
14. **Reintentar la devolución `failed` de una venta cancelada no se puede** (409): `guard_payment_refund`
    hace final el `failed` y no deja otra devolución sobre una venta cancelada. Alternativa: permitirlo en el
    trigger si la última devolución del pago está `failed`, sin pasar de lo cobrado (migración).
15. **La auditoría no se puede listar con el rol de la app** (solo `INSERT` y `SELECT (id)`): el panel
    responde la forma de siempre vacía con `unavailable: true`. Alternativa: una vista de lectura con permiso.
    - **Hecho** (migración 000021,
      [MR-20261203_019](../migraciones/MR-20261203_019-auditoria-de-solo-lectura-para-el-panel.md)): el panel
      lee `audit.audits_panel`, una vista de solo lectura del migrador que quita las claves sensibles de
      `old_values`/`new_values`. El permiso va al rol sin login `vecipaya_lector_auditoria` (lo crea
      `aprovisionar.sql` y se lo da al runtime). El runtime sigue sin leer, cambiar, borrar ni vaciar
      `audit.audits`; `unavailable: true` queda solo si falta ese permiso.
    - **La retención de la auditoría es de dos años** (hecho 12, decidido el 2026-12-05).
16. **Borrar la cuenta anonimiza** (requisito de Apple, misma respuesta): nombre «Cuenta eliminada», correo
    `eliminada-<id>@vecipaya.invalid`, sin teléfono, clave ni 2FA, `status = 0`, `deleted_at`; retira sus
    direcciones (cierra la residencia), desactiva perfiles, membresías y celador, y borra tokens y
    dispositivos. Las ventas conservan su copia de la dirección (`sale_addresses`). Antes se borraba la fila.
    Alternativa: borrar de verdad la cuenta que no tenga nada a su nombre.
17. **La lista de pagos incluye el pago pendiente del efectivo y del fiado** (en MySQL nacía al cobrar).
18. **Tableros:** «aprobadas sin pagar» son las `approved` con saldo y su monto es `outstanding`; «negocio sin
    dueño» mira la membresía `owner` activa; el buscador compara el número del pedido como texto.
19. **Alta de domiciliario desde el panel** por `VinculosDelRol` y `RolesDelUsuario::cambiar` (un comprador
    pasa a domiciliario y pierde el rol de comprador, como el `rol = 3` de antes).
20. **El panel de productos vuelve a contar lo vendido** (`sold`): suma de `sale_items` sin borradores; lo
    pesado cuenta 1 por línea, como el `amount` de antes.

**Facturación y gastos**

21. **El comprobante se emite al entregar, sin guarda**, después del commit y dentro de un try; lo que falte lo
    recuperan `facturas:emitir` y el botón del panel. La venta de mostrador no lleva (404, como antes).
22. **Anular una factura nunca borra** (`status = 0`, `void_reason`, `voided_at`, `voided_by`).
23. **El consecutivo sigue siendo «el último del año + 1»** con índice único; el choque (23505) se reintenta.
    Alternativa: una secuencia por año (migración).
24. **La foto del comprobante usa la copia de la venta** (`sale_addresses.address_line`,
    `sale_items.product_name`, NIT y razón social de `organizations`).
25. **Quitar un gasto:** el fijo de meses anteriores termina con `ends_at` (los meses viejos siguen contando);
    el de este mes o de una vez se borra con sus `monthly_expenses`. Gastos en inglés sin CHECK, API en
    español. Alternativa: no borrar nunca y quitar el permiso.
26. **`catalogo:ordenar-categorias` retira en vez de borrar** ofertas (el kardex las cita);
    `drogueria:traer-productos` crea las ofertas con su apertura de kardex.
27. **Semillas:** `db:seed` en la V3 comprueba los catálogos y corre `v3:cuentas-de-prueba` (pide
    `V3_CLAVE_DE_PRUEBA`); las semillas de MySQL se niegan a correr en PostgreSQL. Se borraron los modelos
    sueltos `VentaDeMostrador`, `LineaDeVentaDeMostrador` y `Rol`.

**Reportes e inversionista**

28. **Reportes y Excel cuentan solo pedidos** (`app`/`chat`), no el mostrador, como antes.
29. **Ingreso por línea = `line_total`** (antes `amount × unit_price`, que en lo pesado daba el precio de un
    kilo); lo pesado cuenta 1 unidad.
30. **Excel financiero: solo pagos `succeeded`**, fecha = último `paid_at`, ingreso = `net_paid` (resta
    devoluciones). «Pagos a negocios» son los giros pagados por mes del giro (antes, vendido − domicilio).
31. **Excel comercial y operacional:** importes de la venta; «Nuevo» es la primera compra dentro del periodo
    (antes todos salían «Nuevo»); cancelaciones y activos ya no salen vacíos (comparaban textos inexistentes).
32. **Inversionista:** comprador = rol calculado 1; residentes por membresía abierta o cerrada (ADR-008
    hecho 12).

**Mercadeo**

33. **Los usos de cupones y promociones salen de `sale_discounts`** de las ventas que cuentan (ADR-006, hecho
    12): cancelar devuelve el uso solo, y el borrador de Bold lo aparta mientras espera (hasta una hora) pero
    no si el cobro falló. Un solo escritor (`ArmadoDelPedido`); quien llega tarde con la cotización vieja recibe 422.
34. **Retirar en vez de borrar:** el cupón, banner o anunciante que otra tabla cita queda `status = -1`, fuera
    de listas y de la app; un banner con eventos se retira. Lo que nada cita se borra.
35. **Envío gratis con tope de usos: 422 «no disponible»**: no deja fila en `sale_discounts`, así que sus usos
    no se pueden contar. Sin tope funciona igual. Alternativa: migración para una fila del domicilio.
36. **Porcentaje de la promoción de 0 a 100** (CHECK); la API sigue con la fracción. Tipo en inglés
    (`none`, `percentage`, `buy_x_pay_y`). El cupón de un anunciante se apunta como `advertiser`.
37. **Segmento por conjunto del push:** residencias abiertas o cerradas (ADR-008 hecho 12). Alternativa: solo
    abiertas, más lógico para un push.
38. **Cotizar con un cupón malo responde 422** (antes 500), igual que al pedir.

**Contabilidad (§1)**

39. VERIFIED: ningún código escribe `ledger_*` ni `reconciliations`, y ningún código lee una tabla parecida
    de MySQL.

### Quién paga el descuento (decisión del dueño del 2026-12-04)

40. **A la tienda solo se le resta el descuento que paga ella** (`sale_discounts.funding_source`). Aprobado
    por el dueño el 2026-12-04.
    - `business`: la promoción de la tienda y el cupón con `business_id` (sin anunciante). Lo resta el corte
      (`LiquidacionService::repartir`: renglón `discount` y total `discounts`), «cuánto te queda» y las ventas
      de la tienda (`VentasDelNegocio::IMPORTE_APP`).
    - `platform`: el cupón sin tienda ni anunciante. Es un costo de la plataforma: el corte le paga a la tienda
      el subtotal entero y el ingreso del inversionista lo resta (`descuentos_plataforma`).
    - `advertiser`: el cupón con `advertiser_id` (gana aunque tenga tienda). La plataforma se lo paga a la
      tienda en el corte y queda por cobrárselo al anunciante (`por_cobrar_anunciantes` del inversionista;
      `sale_discounts.advertiser_id` dice a quién).
    - Un cupón sin nada que diga quién lo paga es de la plataforma; el envío gratis no deja fila en
      `sale_discounts` (rebaja el domicilio, `delivery_subsidy`) y ya lo pone la plataforma.
    - La comisión sigue sobre el subtotal menos todo el descuento (`EconomiaDelPedido`), como antes.
      Alternativa: cobrarla sobre lo que recibe la tienda. **Cambiado por el hecho 41.**
    - Antes el corte le restaba a la tienda todo `sales.discount`: el cupón de la plataforma lo pagaba ella.

### La comisión sobre lo que recibe la tienda (decisión del dueño del 2026-12-04)

41. **La comisión se cobra sobre lo que recibe la tienda:** el subtotal menos solo el descuento que paga ella
    (`funding_source = business`). Aprobado por el dueño el 2026-12-04; reemplaza la última viñeta del hecho 40.
    - El cupón de la plataforma y el del anunciante no la bajan: la tienda recibe el subtotal entero en el corte.
      La promoción de la tienda y su cupón sí.
    - Se calcula una vez al pedir (`EconomiaDelPedido`, con el mismo reparto de cupón y promoción que
      `ArmadoDelPedido` guarda en `sale_discounts`) y se congela en `sales.platform_fee`. El corte
      (`LiquidacionService`), «cuánto te queda» (`CuentaDelNegocio`) y el inversionista leen esa columna.
    - Lo ya vendido no se recalcula: la migración copia la comisión de MySQL tal como se cobró, y los pedidos
      de la V3 anteriores a este cambio conservan la suya.
    - Antes un cupón de la plataforma de 50 % le bajaba a la mitad la comisión a la tienda que cobraba todo.

### El cuadre diario con Bold (decisión del dueño del 2026-12-05)

42. **Cada madrugada se cuadra el día anterior contra Bold** (`pagos:cuadrar-bold`, 05:15 hora de Bogotá).
    Aprobado por el dueño el 2026-12-05; cambia el hecho 39 solo para `reconciliations`: la contabilidad
    (`ledger_*`) sigue apagada hasta que un contador apruebe el plan de cuentas.
    - **Fuente:** nuestro cliente de Bold no tiene una lista de transacciones del día (solo consulta por
      referencia, anulación y reembolso). Se toman nuestros intentos de Bold abiertos ese día y las
      devoluciones con referencia de Bold de ese día, y se le pregunta a Bold por cada uno
      (`checkPayment` y `estadoDeDevolucion`). Lo que Bold cobró con una referencia que no es nuestra no se
      puede ver así; si Bold abre una lista, se cambia la fuente sin tocar las tablas.
    - Una fila por día en `reconciliations` (`provider = bold`, único por periodo) y un renglón por cobro o
      devolución en `reconciliation_items` con su clase (`kind`): `matched`, `missing_in_provider` (aquí
      cobrado y Bold no), `missing_in_ours` (Bold cobró y aquí no), `amount_mismatch` y `provider_error`
      (Bold no contestó: queda `unmatched`, no se da por cuadrado). Repetirlo actualiza los renglones y
      conserva lo resuelto.
    - Lo que Bold cobró y aquí quedó cerrado se marca como cobro sin capturar (ADR-006 hecho 17) y sale en
      «Cobros sin pedido»; resolverlo ahí resuelve también el renglón. El resto se marca revisado con una
      nota obligatoria (quién y cuándo en `resolved_by`/`resolved_at`).
    - El día queda `closed` sin diferencias por revisar y `review` con alguna. Si queda alguna, se manda
      un correo a `ALERTAS_CORREO` (`config/alertas.php`, el mismo de las alertas del equipo; varios separados por
      coma; sin él, al buzón de los avisos de la copia).
    - Panel: «Cuadre con Bold» (solo con la V3), `GET /v1/admin/payments/cuadres` y `/{id}`; resolver y
      volver a cuadrar un día piden `pagos` con nivel gestor.
    - Migración 000027 ([MR-20261205_027](../migraciones/MR-20261205_027-cobro-sin-pedido-y-cuadre-con-bold.md)).

### La promoción en todos los canales (decisión del dueño del 2026-12-06)

43. **2026-12-06: la promoción de la tienda rebaja donde la tienda venda:** el pedido de la app (ya lo hacía),
    la preorden del chat y la venta de mostrador (app y panel). La paga solo la tienda (hecho 40). Mismo motor
    (`DescuentoPorPromocion`: vigencia, tope de usos, no se acumulan) y mismas filas en `sale_discounts`
    (`DescuentosDeLaVenta`); el mostrador la anota en `sales.discount` y su total, pago y caja salen rebajados.
    El precio cambiado a mano en el mostrador ya es la rebaja: la promoción no se suma encima. La tarjeta de la
    preorden lleva `subtotal`, `descuento` y `total` rebajado; al pagarla la cobra el pedido como siempre.

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`:
  - un corte con sus ventas, giros parciales y el tope;
  - el fiado bloqueado por deuda;
  - el arqueo con diferencia y el cierre automático;
  - los reportes del panel y del inversionista;
  - los gastos del negocio;
  - el permiso de borrar quitado, probado con el rol de la app;
  - el aislamiento entre tiendas.
- Recuperación: todo vive en la rama `v3/postgres`.

## Standard exception (if any)

Ninguna.
