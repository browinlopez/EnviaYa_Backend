# ADR-004: Catálogo e inventario en la V3 — el saldo sale del kardex

- **Status:** approved
- **Date:** 2026-12-01
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.3 (rama `v3/postgres`)
- **Review date:** al pasar el módulo de ventas (3.4)

## Context

- VERIFIED: hoy `products_business` guarda el saldo como número que se sobrescribe: `amount`
  (unidades) o `stock_weight` (lo que se mide). `ExistenciasDelPedido` lo descuenta al crear el
  pedido, lo devuelve al cancelar y lo ajusta con el pesaje; la venta de mostrador también lo
  descuenta.
- VERIFIED: en la V3 el saldo (`inventory_stocks`) solo lo mueven los triggers de
  `inventory_movements` y `inventory_reservations`, y el runtime no lo puede escribir.
- VERIFIED: hoy `sale_unit` admite `unidad`, `kg`, `libra`, `gramo` y `litro`. La V3 admite
  `unit`, `kg`, `g`, `l` y `ml`.
- VERIFIED: hoy `expiration_date` va en cada producto de cada tienda. En la V3 el vencimiento va
  por lote (`inventory_batches`).

## Decision

1. **La libra se guarda como gramos**, con porción mínima de 250 g (media libra; el dueño la cambió
   de 500 g el 2026-12-01, ver hecho 3). La API y la app la siguen mostrando como `libra`, y el
   kardex cuadra en gramos.
2. **El dueño sigue escribiendo el saldo** («tengo 20»). El backend calcula la diferencia y
   registra un movimiento `adjustment_in` o `adjustment_out` con autor y clave de idempotencia.
   Al crear la oferta, el saldo inicial es un movimiento `opening`.
3. **El inventario se aparta al pedir y se descuenta al entregar.** Al crear el pedido se crea una
   reserva por línea; el disponible baja igual que hoy. Al entregar, la reserva se consume con un
   movimiento `sale`; al cancelar, se libera. Esto lo implementa el módulo 3.4. En el 3.3 solo
   queda listo el servicio de inventario que lo hará.
4. **Un lote por producto con fecha.** Si una oferta tiene `expiration_date`, se crea un lote sin
   código con esa fecha y el stock va en ese lote. La API sigue mostrando `expiration_date`.
5. Lo vendible que ve la app sale de `v_inventory_availability`, que es saldo físico menos
   reservado y menos lotes vencidos.

## Consequences and risks

- `products.products_id` pasa a `id` y `products_business.busines_products_id` a
  `business_products.id`. La API conserva los nombres de hoy como alias.
- Una oferta vencida deja de ser vendible sola (la vista excluye lotes vencidos). Hoy no pasa.
- Mientras el módulo 3.4 no exista, el pedido sobre la V3 no reserva ni descuenta.

### Hechos que salieron al implementarlo (aprobados por el dueño el 2026-12-01)

Son cosas que el esquema obligó a resolver. El dueño resolvió el 2 (precio con 4 decimales) y el 3
(mínimo de 250 g); el resto quedó aprobado tal como se implementó.

1. **La libra queda marcada en la oferta.** Guardarla en gramos borra la palabra «libra»; deducirla
   de `min_qty = 500` confunde la libra con «gramos de a 500». Se añadió `business_products.display_unit`
   (`lb` o nulo) con su CHECK ([MR-20261201_004](../migraciones/MR-20261201_004-catalogo.md)).
   Alternativa: deducirla de `min_qty`.
2. **Resuelto: `price` con 4 decimales.** Con `numeric(16,2)` el precio de la libra, guardado por
   gramo, volvía exacto solo en múltiplos de 5 pesos (9.002 volvía 9.000). Una migración lo pasa a
   `numeric(16,4)`, junto con `product_price_history.old_price/new_price`, y recrea la vista
   `v_inventory_availability` y el trigger del historial que dependen de él
   ([MR-20261201_005](../migraciones/MR-20261201_005-precio-con-cuatro-decimales.md)). 9.002 la
   libra se guarda como 18,004 por gramo y vuelve 9.002. La API sigue dando el precio con 2
   decimales. El costo ya usaba `unit_cost numeric(16,4)`.
3. **Resuelto: la porción mínima de la libra es 250 g** (media libra), así la app sigue ofreciendo
   ½ libra como hoy. El escalón no cambia: el que mande el dueño, o nulo.
4. **«Tengo N» es lo libre, no lo que hay en el estante**: el saldo nuevo es `N + apartado`, igual que
   el `amount` de hoy, que ya bajaba al pedir. La app sigue leyendo `amount`/`stock_weight` como lo
   vendible (físico − apartado − vencido). Con un lote vencido el dueño ve 0 hasta cambiar la fecha.
5. VERIFIED: `inventory_stocks.unit_code` tiene FK a `(id, sale_unit)` de la oferta y el runtime no
   puede borrar ni corregir esa fila. **Una oferta con existencias registradas ya no cambia de
   unidad** (de unidad a kilo, por ejemplo): responde 422 y pide ayuda al equipo. Gramo ↔ libra sí
   (misma unidad V3). La fila de saldo nace con la primera existencia, no al crear la oferta, para que
   lo copiado o creado en cero todavía pueda elegir unidad. Alternativa: una migración con
   `ON UPDATE CASCADE` y un flujo del equipo que reabra el kardex.
6. VERIFIED: `inventory_movements` y `inventory_stocks` apuntan a la oferta con `RESTRICT`. **Quitar un
   producto pone `is_active = false`** en vez de borrar; agregarlo otra vez lo reactiva con su
   historial. Todos los listados filtran las retiradas.
7. VERIFIED: `ck_products_visibility` no deja un producto general con dueño. **Pasar un producto de
   tendero al catálogo general deja `owner_business_id` nulo**; el origen (`source = business`) se
   conserva. Alternativa: una columna nueva con la tienda que lo propuso.
8. VERIFIED: `lot_code` es obligatorio y no vacío. El lote «sin código» se llama `unico`; cambiar la
   fecha cambia ese mismo lote y el saldo suelto se pasa a él con dos ajustes. Como hoy, mandar
   `expiration_date` vacío no la borra.
9. Al cambiar la unidad (cuando se puede) **el número del precio no cambia**, como en MySQL; el saldo
   sí se convierte (1.000 g son 2 libras).
10. VERIFIED: los triggers no dejan que una tienda ofrezca el producto privado de otra. Agregarlo
    responde 404, copiar el surtido de otra tienda lo salta y la carga por archivo rechaza esa fila.
    En MySQL se podía.
11. `origen` de productos y grupos y el estado de las cargas se guardan en inglés (`business`, `staff`,
    `automatic`, `import`; `pending`, `processing`, `completed`, `failed`). La API los sigue diciendo
    en español.
12. El alias «para todas las tiendas» pasa de `busines_id = 0` a `business_id` nulo: el único de la V3
    es `NULLS NOT DISTINCT` y el 0 no pasaría la FK.
13. Una reserva vence a las 48 horas (`expires_at` es obligatorio). Lo confirma el módulo 3.4.
14. Volver a subir la plantilla no pisa el saldo de lo que se vende al peso: la plantilla cuenta
    unidades.

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`:
  - alta de oferta con saldo inicial;
  - el ajuste «tengo N» crea el movimiento correcto;
  - la libra se guarda en gramos y se lee como libra;
  - una oferta vencida no es vendible;
  - el catálogo de la tienda y la búsqueda;
  - el runtime no escribe `inventory_stocks`;
  - una tienda no ajusta la oferta de otra.
- Recuperación: todo vive en la rama `v3/postgres`.

## Standard exception (if any)

Ninguna.
