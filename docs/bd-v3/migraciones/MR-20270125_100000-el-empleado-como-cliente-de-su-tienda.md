# MR 2027-01-25 10:00 — El empleado como cliente de su tienda

**Migración:** `2027_01_25_100000_el_empleado_como_cliente_de_su_tienda.php` · aditiva · [ADR-011](../adr/ADR-011-el-empleado-como-cliente-de-su-tienda.md).

- `business_customers.is_employee`: la afiliación es la de alguien del equipo de la tienda. Nace en `false`.
- `sales.is_employee_purchase`: el pedido lo hizo un empleado. Nace en `false`; las ventas de antes quedan así.
- Índice parcial `idx_business_customers_business_id_employees` para los empleados de cada tienda.

**Datos:** las columnas llegan con su valor por defecto, sin reescribir la tabla. La misma migración marca a los
empleados de hoy: les crea la ficha de comprador que les falte y los afilia a su tienda con la marca. Es idempotente
(`ON CONFLICT`). Si hiciera falta repetirlo, `php artisan equipo:empleados-como-clientes` hace lo mismo y además
apaga la marca de quien ya no es del equipo.

**Volver atrás:** `down()` quita el índice y las dos columnas. Las fichas de comprador y las afiliaciones
creadas se quedan; solo se pierde la marca de empleado.
