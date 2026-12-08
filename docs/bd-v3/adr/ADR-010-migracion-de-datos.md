# ADR-010: Migración de datos de MySQL a la V3 — reproducir la historia, no apagar los triggers

- **Status:** approved — aprobado por el dueño el 2026-12-03, todas las decisiones tal como están
- **Date:** 2026-12-03
- **Owner/approver:** dueño del producto
- **Related change/ticket:** migración de datos (rama `feature/v3-migracion-de-datos` → `v3/postgres`)
- **Review date:** antes del ensayo general del corte

## Context

- VERIFIED: la V3 tiene 108 triggers que vigilan el ciclo de vida (`guard_sale`, `guard_payment`,
  `guard_fulfillment`, `apply_inventory_*`, `guard_store_credit_movement`, `guard_settlement`…). Varios miran
  «hoy»: vigencia de la promoción (`CURRENT_DATE`), vencimiento de la reserva y del lote (`clock_timestamp()`),
  cupo actual del fiado, vínculo activo del domiciliario.
- VERIFIED: el migrador (`vecipaya_migrador`) es dueño del esquema pero no superusuario; `session_replication_role`
  exige superusuario o un `GRANT SET ON PARAMETER` que hoy no existe.
- VERIFIED en la copia del 2026-12-01: 3.374 pedidos, 2.901 ventas de mostrador, 2.958 pagos, 273 movimientos de
  fiado, 1.907 movimientos de efectivo, 14 cortes (todos en borrador), 3.877 ofertas (todas por unidad).
- La norma (§13) pide ADR para cualquier excepción; la guía de operaciones pide lotes idempotentes y validación.

## Decision

1. **Se reproduce la historia con los mismos pasos de la app; ningún trigger se apaga.** Cada pedido nace
   `pending` y pasa por confirmar, alistar, asignar, despachar, llegar, entregar o cancelar; el kardex, el
   historial de estados y los saldos los escriben los triggers. No se usa `session_replication_role` ni
   `DISABLE TRIGGER`: **no hay excepción a la norma.**
2. **Lo que los guardas miran «hoy» se abre solo durante la carga y se repone al final** (paso `cierre`): las
   promociones entran vigentes y sin tope y recuperan fechas, estado y tope de MySQL; los cupos de fiado entran
   abiertos (9.999.999.999,99) y recuperan el de MySQL; el lote `unico` entra sin fecha y recupera su
   vencimiento; un vínculo tienda–domiciliario quitado se reactiva y vuelve a 0. La validación comprueba que no
   quede nada abierto. Alternativa: crear una función `SECURITY DEFINER` que salte los guardas (excepción).
3. **Se conservan los ids.** Las ventas de mostrador van detrás de los pedidos: `sale_id = max(orderSales_id) +
   venta_id` (y lo mismo para sus líneas); el cruce queda en `migracion.id_map`. Las secuencias se suben antes de
   cargar por encima del mayor id de MySQL y al final quedan en `max(id)`. **Efecto visible:** el número de una
   venta de mostrador cambia (los pedidos, `ORD-{id}` de Bold y el PIN derivado no).
4. **Saldo inicial = vendible de hoy + lo que la historia descontará + lo que deja apartado.** Así, después de
   reproducir entregas, mostrador y pedidos abiertos, `sellable_available` es el `amount`/`stock_weight` de
   MySQL (libra × 500 en gramos). Si ni la historia alcanza para llegar a un saldo negativo de hoy, se anota en
   `migracion.findings` (en la copia actual: 0). Alternativa: una apertura con el saldo de hoy y movimientos de
   venta sin descontar (rompe `guard_sale`).
5. **Horas que MySQL no guardó.** `confirmed_at` y `accepted_at` toman la hora del pedido; `sale_status_history`
   queda con la hora de la migración (lo escribe el trigger con `now()` y es inmutable); las horas reales siguen
   en `sales.*_at` y en la entrega. La copia de la dirección (`sale_addresses`) sale de la dirección como está
   hoy (MySQL no guardaba la del momento).
6. **Pagos.** El de MySQL conserva su id; el pedido sin fila de pago (fiado, cancelados) recibe uno nuevo. Hay
   transacción de Bold solo cuando MySQL tenía intento; a los 4 pedidos abiertos pagados en línea sin intento se
   les crea uno (`ORD-{id}-migracion`) porque capturar con la venta abierta lo exige (ADR-006 hecho 1). Los 194
   pagos fiados con forma «contra entrega» quedan sin forma: la pareja (7, 1) no está en `payment_method_forms`.
   Alternativa: sembrar la pareja (7, 1).
7. **El PIN se deriva con la `APP_KEY` de producción** (ADR-005 §3). El PIN en claro de MySQL no se pasa: los
   pedidos en camino al momento del corte muestran el PIN nuevo en la app. La migración **tiene que correr con la
   `APP_KEY` de producción** o ningún PIN abierto valdrá.
8. **Retención aplicada al copiar** (lo mismo que harían las tareas nocturnas la primera noche): GPS de más de
   90 días y avisos leídos de más de 90 días no se copian; visitantes de portería de más de un año pasan
   anonimizados. En la copia actual no hubo ninguno.
9. **Sesiones.** Pasan los tokens de la app vigentes (nadie tiene que volver a entrar); no pasan sesiones web,
   tokens vencidos ni enlaces de cambio de clave (vencen a los 60 minutos). El token de verificación del correo
   pasa como huella SHA-256: el enlace que ya está en el correo sigue sirviendo.
10. **La migración se niega a seguir** si el origen trae filas en una tabla que esta versión no pasa (cupones,
    devoluciones, compras, etc., hoy vacías), si una línea no tiene oferta en su tienda, si hay descuento sin
    promoción o si un subtotal no cuadra con sus líneas. Mejor parar que inventar.
    - **Corregido el 2026-12-04:** el descuento entero del pedido se apuntaba como una promoción de la tienda;
      el pedido con solo cupón paraba la migración y el de cupón y promoción quedaba pagado entero por la
      tienda. Ahora cada canje (`coupon_redemptions`) es una fila `coupon` con su monto y quien lo paga
      (ADR-009 hecho 40), y la promoción (`orders_promotions`) se queda con el resto. Para si los cupones pasan
      del descuento o si sobra descuento sin promoción. Sin canje pero con `orderssales.coupon_id` (y sin
      promoción), el descuento entero es de ese cupón. Con varias promociones el resto va a la primera
      (MySQL no guardó el monto de cada una). Cupones y anunciantes ya se migran: el cupón entra vigente y
      sin tope y `cierre` le devuelve fechas, estado y topes.
11. Los permisos de área de MySQL mandan; los 3 módulos que solo trae la semilla V3 se conservan.

## Consequences and risks

- Reproducir cuesta tiempo (87 s para toda la copia en local) pero cada fila cumple las mismas reglas que la app.
- Lo que se abre en el paso `preparacion` está abierto hasta `cierre`: la migración corre con la app apagada.
- Si el paso `pedidos` falla, se deshace entero; se corrige y se vuelve a correr desde ahí.

## Validation and rollback/recovery

- `php artisan v3:migrar-datos --validar`: conteos, dinero, inventario por oferta, roles y saldos derivados
  (VERIFIED en `vecipaya_v3_etl`: 0 diferencias sin explicar).
- Pruebas `tests/V3/Migracion` con datos inventados.
- Recuperación: la base V3 se recrea y se vuelve a migrar; MySQL no se toca (ver `MIGRACION-DE-DATOS.md`).

## Standard exception (if any)

Ninguna (decisión 1).
