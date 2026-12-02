# Mapeo de la base de hoy (MySQL) a la V3

Lo construimos aquí porque los CSV de mapeo que cita la guía no se entregaron. Este primer corte
va **tabla a tabla**. Las columnas y los valores de estado se completan en la hoja de decisión de
cada módulo, antes de tocar su código.

Estado: **ASSUMPTION** hasta que el módulo lo confirme, **VERIFIED** cuando el módulo pase con
sus pruebas.

| Módulo | Hoy (MySQL) | V3 | Estado |
|---|---|---|---|
| Identidad | `user` | `users` | VERIFIED |
| Identidad | `user.rol`, `user.access_level` | `roles`, `user_roles`, `business_memberships`, `complex_role_memberships` | VERIFIED |
| Identidad | `model_has_roles`, `role_has_permissions` (Spatie, sin uso) | — (no se pasan) | VERIFIED |
| Identidad | `areas`, `area_module` | `areas`, `area_modules` (nueva, MR-20261201_002) | VERIFIED |
| Identidad | `buyer` | `buyers` | VERIFIED |
| Identidad | `owner` | `owners` | VERIFIED |
| Identidad | `domiciliary` | `couriers` | VERIFIED |
| Negocios | `business` | `organizations` + `businesses` | VERIFIED |
| Negocios | `owner_busines` | `business_owners` + `business_memberships` (`owner`) | VERIFIED |
| Negocios | `business_domiciliary` | `business_couriers` | VERIFIED |
| Negocios | `business_user_affiliations` | `business_customers` (nueva, MR-20261201_003) | VERIFIED |
| Negocios | `business_user_favorites` | `business_user_favorites` | VERIFIED |
| Negocios | `business_reviews` | `business_reviews` | VERIFIED |
| Negocios | `business_hours` | `business_hour_intervals` / `business_hour_exceptions` | VERIFIED (vacía, no se pasa) |
| Negocios | `category_business` | `business_categories` | VERIFIED |
| Negocios | `user_address`, `alias` | `user_addresses` (+ `complex_towers` / `complex_units`), `address_aliases` | VERIFIED |
| Negocios | `countries`, `departments`, `municipalities` | iguales | VERIFIED |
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

## Identidad, columna a columna (VERIFIED, módulo 3.1)

La API sigue publicando los nombres de MySQL: los modelos los traducen (`NombresDeAntes` y los
accesores de `User`). Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Identidad`.

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `user.user_id` | `users.id` | `user_id` sigue en la respuesta como alias de lectura |
| `user.state` (tinyint, nulo) | `users.status` (smallint, 1 por defecto) | `state` sale como booleano, igual que antes |
| `user.rol` | calculado | 1 `user_roles`→`buyer` · 2 `business_memberships` activa→`owner` · 3 `courier` · 4 `admin_gestor`/`admin_consulta` · 5 `complex_role_memberships` activa→`complex_admin` · 6 →`guard` · 7 `investor`. Prioridad 4>7>5>6>2>3>1 (ADR-002) |
| `user.access_level` | calculado | `consulta` solo con `admin_consulta` y sin `admin_gestor`; si no, `gestor` |
| `user.email_verification_token` | `users.email_verification_token_hash` (SHA-256) | la respuesta lo devuelve `null`; el token solo viaja en el correo |
| `user.area_id`, `email_verified_*`, `policy_*`, `two_factor_*`, `remember_token`, `must_change_password` | iguales en `users` | `policy_ip` pasa a `inet` |
| — | `users.deleted_at` | nuevo; oculto en la respuesta y sin uso todavía |
| `buyer.buyer_id`, `state`, `belongs_to_complex` | `buyers.id`, `status`, `is_complex_resident` (boolean) | la respuesta sigue con 0/1 |
| `owner.owner_id`, `birthdate`, `state` | `owners.id`, `birth_date`, `status` | |
| `domiciliary.domiciliary_id`, `available`, `state`, `registrado_por_negocio` | `couriers.id`, `is_available` (boolean), `status`, `registered_by_business_id` | `available` sale 0/1 |
| `complex_staff.state` | `complex_staff.is_active` | la ficha del conjunto; el rol 5/6 sale de `complex_role_memberships` |
| `areas.state` | `areas.status` | |
| `owner_busines` | `business_owners` (+ `business_memberships` con rol `owner`) | ver «Negocios y territorio» |

## Negocios y territorio, columna a columna (VERIFIED, módulo 3.2)

Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Negocios`. Los modelos publican los
nombres de MySQL (`NombresDeAntes`, accesores y pivotes `VinculoDelDueno` /
`VinculoDelDomiciliario`).

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `business.busines_id` | `businesses.id` | `busines_id` sigue en la respuesta como alias de lectura |
| `business.razonSocial_DCD`, `NIT` | `organizations.legal_name`, `tax_id` (`country_id` = Colombia, `COL`) | una organización por negocio; sin razón social `legal_name` toma el nombre y la API ve `null`. El NIT es único por país: dos locales con el mismo NIT comparten organización (ADR-003, por aprobar) |
| `business.type` | `businesses.business_category_id` | alias `type` (entero) |
| `business.state` (tinyint) | `businesses.is_active` (boolean) | la API sigue leyendo 0/1 |
| `business.accepting_orders` | `businesses.is_accepting_orders` | sale booleano, como el molde de antes |
| `business.qualification`, `logo`, `description`, `latitude`, `longitude`, `municipality_id`, `max_courier_cash`, `credit_debt_cap`, `accepting_changed_at`, `accepting_until`, timestamps | iguales | |
| — | `businesses.organization_id`, `timezone` (`America/Bogota`), `currency` (`COP`) | nuevas; ocultas en la respuesta |
| `owner_busines(owner_id, busines_id, state)` | `business_owners(owner_id, business_id, status)` + `business_memberships(user_id, business_id, role_id=owner, is_active)` | se escriben juntas (`DuenosDelNegocio`); quién administra qué lo dice la membresía activa (la misma que da el rol 2). El `pivot` sigue diciendo `owner_id`, `busines_id`, `state` |
| `business_domiciliary(busines_id, domiciliary_id, state)` | `business_couriers(business_id, courier_id, status)` | el `pivot` sigue diciendo `domiciliary_id`, `busines_id`, `state` |
| `business_user_affiliations(id, user_id, busines_id)` | `business_customers(id, user_id, business_id, created_at)` | tope de tres por tipo de negocio en el backend; `created_at` oculta |
| `business_user_favorites(…, busines_id)` | `business_user_favorites(…, business_id)` | |
| `business_reviews.reviews_id`, `busines_id`, `state` | `id`, `business_id`, `status` | `buyer_id` apunta a `buyers.id` |
| `category_business` | `business_categories` | mismas columnas e ids 1–4 |
| `user_address.address_id`, `state`, `nombre` | `user_addresses.id`, `status`, `name` | alias de lectura y escritura |
| `user_address.tower`, `apartment` (texto) | `complex_unit_id` → `complex_units.unit_code` y `complex_towers.code` | se buscan o crean al guardar; el texto se normaliza («T2», «Torre 2», «torre 02» → `2`; «Apto 502» → `502`). La API devuelve el código, no el texto tecleado. Con `complex_id` la torre y el apartamento son obligatorios (CHECK de la V3) |
| `alias.alias_id` | `address_aliases.id` | alias de lectura |
| `buyer_complex` | — (pendiente del módulo de conjuntos) | mientras tanto el conjunto queda en la dirección y en `buyers.is_complex_resident` |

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
