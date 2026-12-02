# Mapeo de la base de hoy (MySQL) a la V3

Lo construimos aquí porque los CSV de mapeo que cita la guía no se entregaron. Este primer corte
va **tabla a tabla**. Las columnas y los valores de estado se completan en la hoja de decisión de
cada módulo, antes de tocar su código.

Estado: **ASSUMPTION** hasta que el módulo lo confirme, **VERIFIED** cuando el módulo pase con
sus pruebas.

| Módulo | Hoy (MySQL) | V3 | Estado |
|---|---|---|---|
| Identidad | `user` | `users` | ASSUMPTION |
| Identidad | `rol`, `model_has_roles`, `role_has_permissions` | `roles`, `user_roles`, `role_permissions`, `permissions` | ASSUMPTION |
| Identidad | `area_module` | `areas` + permisos por rol | ASSUMPTION |
| Identidad | `buyer` | `buyers` | ASSUMPTION |
| Identidad | `owner` | `owners` | ASSUMPTION |
| Identidad | `domiciliary` | `couriers` | ASSUMPTION |
| Negocios | `business` | `organizations` + `businesses` | ASSUMPTION |
| Negocios | `owner_busines` | `business_owners` / `business_memberships` | ASSUMPTION |
| Negocios | `business_user_affiliations` | `business_memberships` | ASSUMPTION |
| Negocios | `business_hours` | `business_hour_intervals` / `business_hour_exceptions` | ASSUMPTION |
| Negocios | `category_business` | `business_categories` | ASSUMPTION |
| Negocios | `user_address`, `alias` | `user_addresses`, `address_aliases` | ASSUMPTION |
| Catálogo | `products` | `products` | ASSUMPTION |
| Catálogo | `products_business` | `business_products` + `inventory_stocks` / `inventory_movements` | ASSUMPTION |
| Catálogo | `category` | `categories` | ASSUMPTION |
| Ventas | `orderssales`, `ventas_mostrador` | `sales` (canal `app` / `pos` / `chat`) | ASSUMPTION |
| Ventas | `orderssales_detail`, `ventas_mostrador_lineas` | `sale_items` | ASSUMPTION |
| Ventas | `status_history` | `sale_status_history` | ASSUMPTION |
| Ventas | `coupon_redemptions`, `orders_promotions` | `sale_discounts` | ASSUMPTION |
| Ventas | preórdenes en `messages.content` (JSON) | `preorders` + `preorder_items` | ASSUMPTION |
| Compras | `orderspurchase`, `orderspursh_detail` | `purchase_orders`, `purchase_order_items` | ASSUMPTION |
| Pagos | `payments` | `payments` + `payment_intents` / `payment_transactions` / `payment_refunds` | ASSUMPTION |
| Logística | `order_geolocation` | `courier_location_history` | ASSUMPTION |
| Logística | `novedades_de_entrega` | `delivery_issues` | ASSUMPTION |
| Finanzas | `gastos_del_negocio`, `gastos_*` | `business_expenses`, `monthly_expenses` | ASSUMPTION |
| Soporte | `pqrs`, `pqrs_notes` | `support_requests`, `support_request_notes` | ASSUMPTION |

## Nuevo en la V3, sin equivalente hoy

Kardex de inventario y lotes, libro contable (ledger), cajas y turnos, asignaciones y eventos de
entrega, conciliaciones, desembolsos (`payouts`), reembolsos, historial de precios, recepción de
compras, devoluciones, direcciones y cumplimiento de cada venta, y torres e inmuebles de los
conjuntos.

## Catálogos que conservan sus ids (VERIFIED en `semilla_referencia.sql`)

| Catálogo | Ids | Por qué |
|---|---|---|
| `payment_methods` | 1 efectivo · 2 crédito · 3 débito · 4 transferencia (PSE) · 5 QR · 6 móvil · 7 crédito de la tienda | La app manda `methods_id` con estos números |
| `payment_forms` | 1 contra entrega · 2 anticipado · 3 único | Igual que hoy |
| `document_types` | 1 CC … 6 RC | Igual que hoy |
| `address_aliases` | 1 Casa … 5 Pareja | Igual que hoy |
| `business_categories` | 1 Tienda · 2 Farmacia · 3 Restaurante · 4 Repuestos | La app filtra por estos ids |
| `countries` / `departments` / `municipalities` | Los de hoy (DANE) | Las direcciones guardadas los referencian |
