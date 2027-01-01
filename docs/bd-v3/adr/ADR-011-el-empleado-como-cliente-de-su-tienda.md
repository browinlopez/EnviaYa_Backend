# ADR-011: El empleado como cliente de su tienda

- **Status:** approved
- **Date:** 2026-12-31
- **Owner/approver:** dueño del producto
- **Related change/ticket:** «los empleados de la tienda también compran en ella»

## Context

- Los administradores de una tienda (`business_memberships`, rol `manager`) y sus domiciliarios
  (`business_couriers`) no tenían fila en `buyers`: no podían pedir ni recibir fiado.
- `user.rol` es uno solo y decide la app que se ve. Cambiarlo a comprador les quitaría la tienda o el
  reparto.
- La app manda `X-Negocio` en todo, y `ComoLaTienda` convierte al administrador en el dueño.

## Decision

1. **El rol no cambia.** El empleado recibe una fila en `buyers` sin tocar `user_roles`.
2. **Queda afiliado a su tienda con una marca:** `business_customers.is_employee`. Esa afiliación no
   pide dirección ni cuenta para el tope de tres por tipo.
3. **Compra con rutas propias, `/v1/mi-tienda/*`.** La tienda sale de su vínculo activo, nunca de
   `X-Negocio` ni del cuerpo. El pedido siempre es para recoger, sin domicilio, y usa las mismas reglas
   de precio, horario, inventario, promociones y medios de pago que el de cualquier cliente.
4. **El pedido guarda que es de empleado:** `sales.is_employee_purchase`. Se guarda y no se calcula,
   para que la etiqueta no cambie si la persona sale del equipo.
5. **Su único beneficio es el cupo de fiado.** Lo asigna el dueño con las rutas de siempre y respeta el
   tope de la tienda (`credit_debt_cap`).
6. **Al salir del equipo la marca se apaga**, pero la afiliación, el cupo y la deuda se quedan.
7. **Empleado es administrador o domiciliario activo.** El dueño no: es su propia tienda.

## Consequences and risks

- La marca se mantiene al día desde el equipo, el alta y la baja de domiciliarios y el panel. La
  migración marca a los empleados de antes; `php artisan equipo:empleados-como-clientes` lo repite si hace falta.
- Un domiciliario nunca queda asignado a su propio pedido (`ReglasDeDespacho`).
- Las respuestas ganan campos (`es_empleado`, `pedido_de_empleado`); ninguno se quita ni cambia.
