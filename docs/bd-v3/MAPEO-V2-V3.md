# Mapeo de la base anterior (MySQL) a la V3

> **Estado (2026-12-24): registro histórico.** La base de hoy es la V3; donde dice «hoy (MySQL)» se lee «antes».
> Sirve para entender un nombre viejo. No incluye las tablas que nacieron en la V3 después del paso: esas están
> en el diccionario de datos.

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
| Catálogo | `products` | `products` | VERIFIED |
| Catálogo | `products_business` | `business_products` + `inventory_stocks` / `inventory_movements` / `inventory_batches` | VERIFIED |
| Catálogo | `category` | `categories` | VERIFIED |
| Catálogo | `category_category_business` | `category_business_categories` | VERIFIED |
| Catálogo | `category_business` | `business_categories` | VERIFIED |
| Catálogo | `product_groups`, `product_aliases`, `catalog_uploads` | iguales | VERIFIED |
| Catálogo | `pharmacy_products`, `restaurant_products`, `car_parts_products`, `grocery_products` | iguales | VERIFIED |
| Ventas | `orderssales`, `ventas_mostrador` | `sales` (canal `app` / `pos` / `chat`) + `sale_fulfillments` + `sale_addresses` + `payments` (el medio) | VERIFIED |
| Ventas | `orderssales_detail`, `ventas_mostrador_lineas` | `sale_items` + `inventory_reservations` | VERIFIED |
| Ventas | `status_history` | `sale_status_history` (lo llena el trigger, sin motivo) | VERIFIED |
| Ventas | `coupon_redemptions`, `orders_promotions` | `sale_discounts` (catálogos de cupones y promociones: mercadeo) | VERIFIED (solo la escritura del descuento) |
| Ventas | preórdenes en `messages.content` (JSON) y `preorders` | `preorders` + `preorder_items` + `preorder_events` | VERIFIED |
| Compras | `orderspurchase`, `orderspursh_detail` | `purchase_orders`, `purchase_order_items` | VERIFIED (sin uso: ninguna ruta, modelo ni servicio las toca en Devs ni en la V3; vacías en producción y `TablasSinMigrar` frena el corte si traen filas) |
| Pagos | `payments`, `payment_intents`, `payment_transactions`, `payment_events` | `payments` + `payment_intents` / `payment_transactions` / `payment_events` / `payment_refunds` | VERIFIED |
| Pagos | `store_credits`, `store_credit_movements` (fiado) | `store_credits` + `store_credit_movements` + `v_store_credit_balances` | VERIFIED |
| Logística | `orderssales.domiciliary_id` (+ `status_history` al soltar) | `delivery_assignments` + `delivery_events` + `delivery_proofs` | VERIFIED |
| Logística | `order_geolocation` | `courier_location_history` + `v_courier_current_locations` | VERIFIED |
| Logística | `novedades_de_entrega` | `delivery_issues` | VERIFIED |
| Logística | `domiciliary_documents` | `courier_documents` | VERIFIED |
| Logística | `domiciliary_reviews`, `user_reviews` | `courier_reviews`, `user_reviews` | VERIFIED |
| Logística | `cash_movements`, `cash_deposits` | iguales + `v_courier_cash_balances` | VERIFIED |
| Logística | `safety_incidents` (SOS) | `safety_incidents` | VERIFIED |
| Finanzas | `gastos_del_negocio`, `gastos_del_mes` | `business_expenses`, `monthly_expenses` | VERIFIED |
| Finanzas | `settlements` (pago dentro del corte: `paid_at`, `payment_reference`) | `settlements` + `payouts` + `v_settlement_payouts` | VERIFIED |
| Finanzas | `settlement_items` | `settlement_items` (`sale_id`, `settlement_type`) | VERIFIED |
| Finanzas | `ventas_mostrador.settlement_id` (QR), `cash_deposits.settlement_id` | renglón `pos` del corte; `cash_deposits.settlement_id` | VERIFIED |
| Finanzas | — (sin arqueo) | `cash_register_closures` + `v_cash_session_balances` | VERIFIED |
| Finanzas | — | `ledger_*`, `reconciliations` (sin uso hasta el plan de cuentas) | VERIFIED |
| Facturación | `invoices` | `invoices` (+ `resolutions`, `certificates` sin uso) | VERIFIED |
| Mercadeo | `promotions`, `promotion_products`, `coupons`, `advertisers`, `ad_campaigns`, `banners`, `banner_events`, `featured_businesses`, `push_campaigns` | iguales (`status`, columnas en inglés) | VERIFIED |
| Mercadeo | `orders_promotions`, `coupon_redemptions` | `sale_discounts` (+ `v_coupon_usage`) | VERIFIED |
| Reportes | `orderssales`, `orderssales_detail`, `payments` en reportes, Excel e inversionista | `PedidosComoAntes`, `sale_items`, `v_sale_payment_totals`, `CobrosDeLosPedidos` | VERIFIED |
| Identidad | `user` (baja de la cuenta) | `users` anonimizado (`status = 0`, `deleted_at`) | VERIFIED |
| Conjuntos | `residential_complexes` | `residential_complexes` (+ forma declarada, MR-20261202_014) | VERIFIED |
| Conjuntos | `buyer_complex` | `complex_unit_memberships` (+ `v_complex_active_residents`) | VERIFIED |
| Conjuntos | `complex_staff`, `complex_shifts` | iguales (+ `complex_role_memberships` para el rol) | VERIFIED |
| Conjuntos | `complex_entries` (`orders` JSON, `orders_count`) | `complex_entries` + `complex_entry_sales` | VERIFIED |
| Conjuntos | `complex_entry_requests`, `complex_change_requests` | iguales | VERIFIED |
| Comunicación | `chats`, `chat_participants`, `messages` | iguales (`id`; `role_id` al catálogo `roles`) | VERIFIED |
| Comunicación | `chat_reports` | `chat_reports` | VERIFIED |
| Comunicación | `notifications` | `notifications` (+ poda de leídos a 90 días) | VERIFIED |
| Soporte | `pqrs`, `pqrs_notes` | `support_requests`, `support_request_notes` | VERIFIED |
| Soporte | `landing_requests` | `landing_requests` | VERIFIED |
| Soporte | `client_errors` | `client_errors` | VERIFIED |
| Reseñas (panel) | `business_reviews`, `domiciliary_reviews`, `user_reviews` | `business_reviews`, `courier_reviews`, `user_reviews` | VERIFIED |
| Comunicación | — | `reasons` (ningún código la lee; no se pasa nada) | VERIFIED |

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
| `business_user_affiliations(id, user_id, busines_id, address_id)` | `business_customers(id, user_id, business_id, address_id, created_at)` | tres por tipo alrededor de cada dirección (ADR-003, 2026-12-04); `created_at` oculta |
| `business_user_favorites(…, busines_id)` | `business_user_favorites(…, business_id)` | |
| `business_reviews.reviews_id`, `busines_id`, `state` | `id`, `business_id`, `status` | `buyer_id` apunta a `buyers.id` |
| `category_business` | `business_categories` | mismas columnas e ids 1–4 |
| `user_address.address_id`, `state`, `nombre` | `user_addresses.id`, `status`, `name` | alias de lectura y escritura |
| `user_address.tower`, `apartment` (texto) | `complex_unit_id` → `complex_units.unit_code` y `complex_towers.code` | se buscan o crean al guardar; el texto se normaliza («T2», «Torre 2», «torre 02» → `2`; «Apto 502» → `502`). La API devuelve el código, no el texto tecleado. Con `complex_id` la torre y el apartamento son obligatorios (CHECK de la V3) |
| `alias.alias_id` | `address_aliases.id` | alias de lectura |
| `buyer_complex` | — (pendiente del módulo de conjuntos) | mientras tanto el conjunto queda en la dirección y en `buyers.is_complex_resident` |

## Catálogo e inventario, columna a columna (VERIFIED, módulo 3.3)

Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Catalogo`. Los modelos publican los
nombres de MySQL (`NombresDeAntes`, `Concerns\OfertaComoAntes` y el pivote `OfertaEnLaTienda`). El
saldo ya no es una columna: lo escribe `Inventario\InventarioV3` con movimientos (ADR-004).

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `products.products_id`, `state` | `products.id`, `status` | alias de lectura; `state` sigue en 0/1 |
| `products.variante`, `requiere_frio` | `variant`, `requires_refrigeration` (boolean) | |
| `products.origen` | `source` | en inglés: `tendero`→`business`, `equipo`→`staff`, `automatico`→`automatic`, `excel`→`import`, `migracion`→`migration`; la API sigue viendo `origen` en español |
| `products.busines_id_propietario`, `en_catalogo_general`, `revisado_at` | `owner_business_id`, `is_in_global_catalog`, `reviewed_at` | CHECK: un producto con dueño no puede ser general; pasarlo al general deja `owner_business_id` nulo (ADR-004, por aprobar) |
| `products_business.busines_products_id`, `busines_id`, `products_id` | `business_products.id`, `business_id`, `product_id` | alias de lectura |
| `products_business.sale_unit` (`unidad`, `kg`, `libra`, `gramo`, `litro`) | `sale_unit` (`unit`, `kg`, `g`, `l`) + `display_unit` (`lb`, MR-20261201_004) | la libra va en gramos: precio ÷ 500; porciones y saldo × 500; la API sigue diciendo `libra` |
| `products_business.price` | `price` (por `sale_unit`) | numeric(16,4) (MR-20261201_005): el de la libra, por gramo, vuelve exacto; la API lo sigue dando con 2 decimales |
| `products_business.costo` | `unit_cost` (numeric 16,4) | por la misma unidad que el precio |
| `products_business.por_valor` | `allows_value_based_sale` | |
| `products_business.min_qty`, `step_qty` | iguales, en la unidad V3 | la libra tiene porción mínima de 250 g (media libra, como hoy) |
| `products_business.amount`, `stock_weight` | `v_inventory_availability.sellable_available` | se leen, no se escriben: físico − apartado − vencido. `amount` para lo que va por unidad, `stock_weight` para lo que se mide |
| `products_business.expiration_date` | `inventory_batches` (un lote `unico` por oferta) | el saldo vive en el lote; lo vencido deja de ser vendible |
| — | `business_products.is_active` | quitar un producto lo retira: el kardex no deja borrar la oferta |
| `category.category_id`, `state` | `categories.id`, `status` | alias de lectura |
| `category_category_business` | `category_business_categories` | mismas columnas |
| `product_aliases.alias_id`, `products_id`, `busines_id` (0 = todas) | `id`, `product_id`, `business_id` (NULL = todas) | el único es `NULLS NOT DISTINCT` |
| `product_groups.group_id`, `origen` | `id`, `source` | |
| `catalog_uploads.catalog_upload_id`, `busines_id`, `archivo`, `nombre_original`, `estado`, `filas`, `creados`, `actualizados`, `rechazados`, `resumen` | `id`, `business_id`, `file_path`, `original_filename`, `status`, `row_count`, `created_count`, `updated_count`, `rejected_count`, `summary` | `status` en inglés (`pending`, `processing`, `completed`, `failed`); la API sigue en español |
| `pharmacy_products.registro_invima`, `requiere_formula` | `invima_registration`, `requires_prescription` | |
| `restaurant_products.minutos_preparacion`, `acompanamientos`, `es_vegetariano` | `preparation_minutes`, `side_dishes`, `is_vegetarian` | |
| `car_parts_products.posicion`, `condicion` | `position`, `condition` | |
| — | `product_price_history` | lo llena el trigger al cambiar el precio; `old_price`/`new_price` en numeric(16,4), como el precio |

## Ventas y pedidos, columna a columna (VERIFIED, módulo 3.4)

Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Ventas`. `OrdersSales` y
`OrdersSalesDetail` publican los nombres de MySQL (`NombresDeAntes` y accesores); el estado 1–6 se
calcula (ADR-005 §1; SQL en `OrdersSales::ESTADO_SQL`). Los hechos que salieron de ADR-005 quedaron
aprobados por el dueño el 2026-12-02.

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `orderssales.orderSales_id`, `busines_id`, `buyer_id` | `sales.id`, `business_id`, `buyer_id` (`buyers.id`) | alias de lectura |
| `orderssales.state` (1–6) | `sales.status` + `sale_fulfillments.status` (+ `sales.accepted_at`) | calculado; 2 con pesaje pendiente = `pending` aceptado (MR-20261201_007) |
| `subtotal`, `discount`, `total` | iguales; `total` generada | `subtotal` = suma de `sale_items.line_total` (lo exige `guard_sale`) |
| `domicilio`, `domiciliary_fee`, `platform_fee`, `delivery_subsidy` | `delivery_fee`, `courier_fee`, `platform_fee`, `delivery_subsidy` | |
| `methods_id`, `forms_id`, `payment_state` | `payments.payment_method_id`, `payment_form_id`, `status` | el pedido nace con su pago `pending`; `paid` = `succeeded` |
| `cash_tendered`, `cash_received`, `change_given` | `payments.cash_tendered` | solo si cubre el total (CHECK) |
| `pickup`, `is_scheduled`, `delivery_date`, `pickup_time` | `sales.fulfillment_type`, `sale_fulfillments.scheduled_at`, `fulfilled_at` | ver hecho 16 de ADR-005 |
| `sale_date`, `ready_at`, `dispatched_at`, `llego_at` | `sales.created_at`, `sale_fulfillments.ready_at`, `dispatched_at`, `arrived_at` | |
| `promised_minutes`, `route_polyline`, `route_traced_at`, `recordado_at`, `recordado_15_at` | `sale_fulfillments.promised_minutes`, `route_polyline`, `route_traced_at`, `reminded_at`, `reminded_15_at` | |
| `pin_entrega`, `pin_intentos` | `sale_fulfillments.delivery_pin_hash` (HMAC), `pin_attempts` | el PIN se deriva (ADR-005 §3) |
| `domiciliary_id` | `delivery_assignments.courier_id` | la asignación más reciente |
| `address_id` | `sale_addresses.user_address_id` (+ copia de la dirección) | MR-20261201_007 |
| `weighing_state`, `weighed_at` | calculado de `sale_items.weighed_at` | 0 sin pesaje, 1 por pesar, 2 pesado |
| `coupon_id` | `sale_discounts.coupon_id` | |
| `has_review`, `cash_due` | — / `cash_movements` (`collection`) | `has_review` sale en 0 |
| `stock_descontado` | `inventory_reservations` / movimientos `sale` | aparta al pedir, descuenta al entregar; ni el pedido ni el mostrador se frenan por saldo, que puede quedar negativo como hoy (excepción de ADR-005, MR-20261202_008 y _010) |
| `status_history.motivo`, `created_by` (al cancelar) | `sales.cancellation_reason`, `cancelled_by` | MR-20261202_009 |
| `orderssales_detail.orderDet_id`, `orderSales_id` | `sale_items.id`, `sale_id` | |
| `amount`, `qty_requested`, `qty_final` | `quantity`, `requested_quantity` (unidad del kardex) | `amount` = 1 en lo que va al peso; la libra se lee en libras |
| `unit_price`, `line_total`, `unit_cost` | `unit_price` numeric(16,4) (MR-20261201_006), `line_total` generada, `unit_cost` | en lo pesado o pedido por valor, precio efectivo |
| `sale_unit`, `pedido_por` | `sale_unit` (V3) + oferta `display_unit`, `requested_by_unit` | |
| `ventas_mostrador` (+`_lineas`) | `sales` canal `pos`, `fulfillment_type = immediate`, `cash_register_session_id` | caja `principal` y turno diario automáticos (ADR-005 §2) |
| `preorders.status` (`pending`/`confirmed`/`paid`/`cancelled`) | `preorders.status` + `confirmed_at` + `sale_id` | `confirmed` en la V3 = ya es venta |
| `preorders.items`, `total`, `ajustada`, `de`, `order_id` | `preorder_items`, calculado, `is_adjusted`, `origin`, `sale_id` | al peso: peso pedido, `requested_by_unit` y `agreed_amount` (ADR-005 hecho 5) |
| `preorder_events.accion`, `antes`, `despues` | `action`, `before_data`, `after_data` | |
| `chats.chat_id`, `busines_id`; `messages.message_id`; `chat_participants.participant_id` | `id`, `business_id`; `id`; `id` | `role_id` apunta a `roles`: el modelo lo traduce al número de rol de la app |
| `notifications.notification_id`, `tipo`, `datos`, `read`, `date`, `state` | `id`, `type`, `data`, `is_read`, `notified_at`, `status` | lo justo para los avisos del pedido |
| `novedades_de_entrega` | `delivery_issues` | la entrega fallida (estado 6) |

## Pagos y fiado, columna a columna (VERIFIED, módulo 3.5)

Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Pagos`. `Payment`, `PaymentIntent`,
`StoreCredit` y `StoreCreditMovement` publican los nombres de MySQL (`NombresDeAntes` y accesores). Los
hechos de ADR-006 que salieron al implementarlo quedaron aprobados por el dueño el 2026-12-02 (el 8, temporal hasta 3.8).

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `payments.payments_id`, `orderSales_id`, `methods_id`, `forms_id` | `payments.id`, `sale_id`, `payment_method_id`, `payment_form_id` | alias de lectura |
| `payments.payment_status` (0/1) | `payments.status = 'succeeded'` (+ `paid_at`) | 1 solo con `succeeded`; los reportes cuentan solo eso |
| `payments.status` (`approved`, `running`, estado de Bold…) | `payments.status` (`pending`, `succeeded`, `failed`, `cancelled`) | la API sigue diciendo `approved`, `rejected`, `running` |
| `payments.payment_date` | `payments.paid_at` (o `created_at` si no se ha cobrado) | |
| `payments.provider`, `provider_payment_id` | iguales | único por proveedor; `bold` en línea, nulo en efectivo y fiado |
| `payments.provider_snapshot`, `redirect_url`, `qr_payload`, `qr_expires_at` | `payment_transactions.response` (+ `next_actions`) | la consulta posterior no borra el QR ni el enlace |
| `payments.refund_status`, `refund_reason`, `refund_snapshot`, `refunded_at` | `payment_refunds` (`status`, `reason`, `provider_refund_id`, `confirmed_at`) | solo totales; `anulada` = `void:<transacción>` (hecho 6) |
| `payments.subtotal`, `total`, `domicilio`, `domiciliary_fee`, `valor_promocion` | — (están en `sales`) | `amount` es lo cobrado |
| `payment_intents.orderSales_id`, `bold_reference_id`, `payload`, `response` | `sale_id`, `provider_reference`, `payload`, `response` | `payload` sin datos del comprador |
| `payment_transactions` | `payment_transactions` (+ `sale_id`, `currency`) | una por intento; solo cambia mientras está `pending` |
| `payment_events.notification_id` (único) | `payment_events` (`provider`, `notification_id`) único + `payment_intent_id`, `processed_at`, `processing_error` | el aviso sin procesar se retoma en el reintento |
| `orderssales.payment_state` | calculado | `store_credit` (fiado), `paid`, `rejected`, `pending_online` (pasarela), `pending_cash` |
| `ventas_mostrador.estado_pago`, `bold_referencia`, `qr_payload`, `comision_pasarela` | pago de la venta `pos` (`pending`/`succeeded`/`failed`/`cancelled`), `payment_intents.provider_reference`, la transacción, `payments.gateway_fee` | `esperando`, `pagada`, `rechazada`, `cancelada` |
| `store_credits.busines_id` | `store_credits.business_id` | alias de lectura |
| `store_credit_movements.type` (`consumo`, `abono`, `reverso`) | `type` (`charge`, `repayment`, `reversal`) | la API sigue en español; el cargo apunta al pago y el reverso a la devolución |
| `store_credit_movements.order_id`, `comprobante_media_id` | `sale_id`, `receipt_media_id` | el movimiento no se edita |
| lo usado del cupo (suma en PHP) | `v_store_credit_balances` (`balance`, `available`) | el cupo lo cuida `guard_store_credit_movement` |
| `payment_methods.methods_id`, `state` | `id`, `status` (+ `code`) | `code` no se publica |
| `payment_method_forms(methods_id, forms_id)` | `payment_method_forms(payment_method_id, payment_form_id)` | las diez parejas de producción en la semilla; el `pivot` sigue diciendo `methods_id`, `forms_id` |

## Logística, columna a columna (VERIFIED, módulo 3.6)

Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Logistica`. `OrderGeolocation`,
`DomiciliaryDocument`, `DomiciliaryReview`, `UserReview`, `CashMovement`, `CashDeposit` y `SafetyIncident`
publican los nombres de MySQL (`NombresDeAntes` y accesores). Los hechos de ADR-007 que salieron al
implementarlo están **pendientes del OK del dueño**.

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `orderssales.domiciliary_id` | `delivery_assignments.courier_id` | una fila por viaje; el domiciliario del pedido es la última asignación que no se devolvió a la tienda |
| soltar: `state` 3 → 2, `domiciliary_id = NULL`, fila en `status_history` | asignación con `ended_at` y `end_reason = returned_to_store`, evento `returned_to_store` con el motivo en `notes`, entrega `dispatched` → `ready` | MR-20261202_013; solo antes de «Llegué» |
| — (despachar, tomar, llegar, entregar, fallar) | `delivery_events`: `assigned`, `accepted` (si lo toma él mismo), `picked_up`, `arrived`, `delivered`, `failed`, `cancelled` | inmutables |
| evidencia en `media_files` (`entity_type = order`, `tipo = entrega`) | igual con `type = entrega` + `delivery_proofs` (`photo`) | al entregar: `pin_verified` (o `manual`) y una `photo` por foto; la foto que llega después se cuelga del mismo evento |
| `orderssales.route_polyline`, `route_traced_at` | `sale_fulfillments.route_polyline`, `route_traced_at` | se traza al despachar; una entrega cerrada ya no se edita |
| `order_geolocation.geolocation_id`, `domiciliary_id`, `orderSales_id`, `state` | `courier_location_history.id`, `courier_id`, `sale_id`, `status` | alias de lectura y escritura; lat/lng con 6 decimales |
| última posición (consulta por moto) | `v_courier_current_locations` | la torre filtra por la ventana de 12 horas |
| — | borrado de lo que pasa de 90 días | `ubicaciones:podar`, diario a las 4:00 (ADR-007 §2); el runtime ya tenía `DELETE` sobre la tabla |
| `domiciliary_documents.domiciliary_id`, `issued_at`, `expires_at`, `state` | `courier_documents.courier_id`, `issued_date`, `expiration_date`, `status` | alias |
| `domiciliary_documents.type` (`cedula`, `licencia`, `soat`, `tecnomecanica`, `arl`, `eps`, `examen_medico`, `otro`) | `type` (`identity_document`, `license`, `soat`, `vehicle_inspection`, `arl`, `eps`, `medical_exam`, `other`) | la API sigue en español |
| `domiciliary_reviews.reviews_id`, `domiciliary_id`, `state` | `courier_reviews.id`, `courier_id`, `status` | sin venta: `has_review` sigue en 0 |
| `user_reviews.reviews_id`, `domiciliary_id`, `state`, timestamps | `user_reviews.id`, `courier_id`, `status`, sin fechas | |
| `cash_movements.domiciliary_id`, `order_id`, `type` (`recaudo`, `consignacion`, `ajuste`) | `courier_id`, `sale_id` (+ `payment_id`), `type` (`collection`, `deposit`, `adjustment`) | el recaudo nace con el pago; la consignación solo después de confirmar el depósito (trigger) |
| saldo = suma en PHP | `v_courier_cash_balances.balance` | |
| `cash_deposits.domiciliary_id`, `busines_id`, `canal` (`consignacion`, `mostrador`), `state` (`pendiente`, `confirmada`, `rechazada`) | `courier_id`, `business_id`, `channel` (`bank_deposit`, `store_counter`), `status` (`pending`, `confirmed`, `rejected`) | la API sigue en español; `idempotency_key` es UUID |
| `business_domiciliary.state = 0` (quitar) | `business_couriers.status = 0` | no se borra: las asignaciones lo referencian |
| `safety_incidents.domiciliary_id`, `order_id`, `state`, `type`, `severity` (`leve`, `moderado`, `grave`) | `courier_id`, `sale_id`, `status`, `type` en inglés, `severity` (`minor`, `moderate`, `severe`) | la API sigue en español |

## Conjuntos, columna a columna (VERIFIED, módulo 3.7)

Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Conjuntos`. `ResidentialComplex`, `ComplexStaff` y
`SolicitudDeEntrada` publican los nombres de MySQL; el libro de la portería se lee con `LibroDeLaPorteria` y los
pedidos con `PedidosComoAntes`, que devuelven las columnas de antes. Los hechos de ADR-008 que salieron al
implementarlo están **pendientes del OK del dueño**.

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `residential_complexes.complex_id`, `state`, `nit`, `require_authorization`, `horas_alerta_adentro` | `id`, `status`, `tax_id`, `requires_authorization`, `inside_alert_hours` | alias de lectura; el panel y la ficha escriben con `ResidentialComplex::columnasV3` |
| `residential_complexes.towers_count`, `apartments_per_tower`, `people_count` | iguales | columnas nuevas en la V3 (MR-20261202_014) |
| `buyer_complex` (`buyer_id`, `complex_id`, `created_at`) | `complex_unit_memberships` (`user_id`, `complex_unit_id`, `role = resident`, `started_at`, `ended_at`) | la abre y la cierra la dirección (`ResidenciaDelVecino`); residentes activos de `v_complex_active_residents` |
| `user_address.tower`, `apartment` (texto) | `complex_units` / `complex_towers` por `complex_unit_id` | ADR-003 §3 |
| `user_address.residency_state`, `residency_reviewed_by`, `residency_reviewed_at` | `complex_unit_memberships.confirmation_status` (`confirmada/pendiente/rechazada` → `confirmed/pending/rejected`), `reviewed_by`, `reviewed_at` | MR-20261203_018; sin la columna, `confirmed` |
| `complex_staff.state` | `complex_staff.is_active` | alias; el permiso va además en `complex_role_memberships` (ADR-002) |
| `complex_entries.domiciliary_id`, `kind` (`domiciliario`, `visitante`, `servicio`, `domicilio_externo`), `method` (`codigo`, `cedula`, `manual`) | `courier_id`, `kind` (`courier`, `visitor`, `service`, `external_delivery`), `method` (`code`, `document`, `manual`) | la API sigue en español |
| `complex_entries.tower`, `apartment` (texto) | `complex_unit_id` | el visitante busca o crea la unidad, como la dirección |
| `complex_entries.orders` (JSON congelado), `orders_count` | `complex_entry_sales` (`complex_entry_id`, `sale_id`) | la puerta de cada pedido es la copia de `sale_addresses`; el libro arma el JSON al leer |
| `complex_entry_requests.tower`, `apartment`, `state` (`pendiente`, `autorizada`, `rechazada`, `vencida`), `kind` | `complex_unit_id`, `status` (`pending`, `approved`, `rejected`, `expired`), `kind` en inglés | contestan los residentes con membresía abierta en la unidad |
| `complex_change_requests.pqrs_id` | `support_request_id` | el estado sale de `support_requests.status` |
| visitantes sin plazo | nombre, documento, teléfono, placa, quién autorizó y notas en nulo al año | `visitantes:anonimizar`, diario 4:10 (ADR-008 §2) |
| filtro `complex_id` de los reportes por `buyer_complex` | EXISTS de una residencia (abierta o cerrada) del comprador en una unidad del conjunto | `GeneradorDeReportes` |

## Comunicación, columna a columna (VERIFIED, módulo 3.7)

Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Comunicacion`. `Pqrs`, `PqrsNote`, `LandingRequest`
y `ChatReport` publican los nombres de MySQL (`NombresDeAntes` y accesores).

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `chats.chat_id`, `messages.message_id`, `chat_participants.participant_id` | `id` | alias; el panel lee `rol` con `RolesDelUsuario::sqlDelRol` y `role_id` traducido al número de la app |
| `notifications.tipo`, `datos`, `read`, `date`, `state` | `type`, `data` (jsonb), `is_read`, `notified_at`, `status` | alias; «sin leer» es `is_read` falso o nulo |
| — | borrado de leídos con `notified_at` de más de 90 días | `avisos:podar`, diario 4:15; índice parcial (MR-20261202_015) |
| `chat_reports.state`, `reason` (`extorsion`, `amenazas`, `mensajes_ofensivos`, `estafa`, `suplantacion`, `otro`) | `status`, `reason` (`extortion`, `threats`, `offensive_messages`, `fraud`, `impersonation`, `other`) | la API sigue en español |
| `pqrs.state`, `order_id`, `domiciliary_id` | `support_requests.status`, `sale_id`, `courier_id` | alias |
| `pqrs.type` (`peticion`, `queja`, `reclamo`, `sugerencia`, `felicitacion`) | `type` (`request`, `complaint`, `claim`, `suggestion`, `compliment`) | la API sigue en español |
| `pqrs.channel` (`app`, `whatsapp`, `llamada`, `correo`, `panel`), `priority` (`baja`, `media`, `alta`) | `channel` (`app`, `whatsapp`, `phone_call`, `email`, `dashboard`), `priority` (`low`, `medium`, `high`) | la API sigue en español |
| `pqrs_notes.pqrs_id` | `support_request_notes.support_request_id` | alias |
| `landing_requests.state`, `type` (`comercio`, `domiciliario`, `vecino`, `conjunto`, `cobertura`, `eliminacion`, `pqrs`, `otro`) | `status`, `type` (`business`, `courier`, `neighbor`, `residential_complex`, `coverage`, `deletion`, `support_request`, `other`) | la API y `por_tipo` siguen en español |
| `client_errors.pantalla`, `mensaje`, `traza` | `screen`, `message`, `stack_trace` | el panel sigue diciendo `pantalla`, `mensaje`, `traza` |
| reseñas `reviews_id`, `state`, `domiciliary_id` | `id`, `status`, `courier_id` | el panel lee `reviews_id`/`state` con alias SQL |

## Finanzas y caja, columna a columna (VERIFIED, módulo 3.8)

Comprobado con `\d` sobre `vecipaya_v3_test` y con `tests/V3/Finanzas`. Los hechos de ADR-009 que salieron al
implementarlo están **pendientes del OK del dueño**.

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `settlements.type` (`business`, `domiciliary`), `domiciliary_id` | `type` (`business`, `courier`), `courier_id` | la API sigue diciendo `domiciliary` |
| `settlements.state` 0 borrador · 1 aprobada · 2 pagada · 3 anulada | `status` (`draft`, `approved`, `cancelled`) + giros | 2 = aprobada con giros que cubren el neto (`v_settlement_payouts.outstanding <= 0`) |
| `settlements.paid_at`, `payment_reference` | `payouts.paid_at`, `provider_reference` (uno o varios giros) | `provider` `bank_transfer` (transferencia) o `nequi`; la API publica el último |
| `settlements.orders_count`, `counter_qr` | calculados de `settlement_items` (pedidos / renglones `pos`) | |
| `settlements.counter_cash` | `cash_deposits.settlement_id` (canal `store_counter`), restado dentro de `carried_in` | el guard exige neto = renglones + arrastre |
| `settlement_items.order_id` | `sale_id` (+ `settlement_type`) | único por venta y tipo |
| `ventas_mostrador.settlement_id` (QR) | renglón del corte con la venta `pos` (neto = total − `gateway_fee`) | |
| borrar un corte en borrador | `status = cancelled` y sus renglones borrados | nada se borra del corte |
| — | `cash_register_closures` (`expected_amount`, `counted_amount`, `notes`) | arqueo del dueño o cierre automático con nota fija |
| `gastos_del_negocio.gasto_id`, `busines_id`, `nombre`, `monto`, `desde`, `hasta` | `business_expenses.id`, `business_id`, `name`, `amount`, `starts_at`, `ends_at` | alias de lectura |
| `gastos_del_negocio.tipo` (`luz`, `agua`, `gas`, `arriendo`, `internet`, `empleados`, `transporte`, `otro`), `frecuencia` (`mensual`, `una_vez`) | `type` (`electricity`, `water`, `gas`, `rent`, `internet`, `payroll`, `transport`, `other`), `frequency` (`monthly`, `one_time`) | la API sigue en español; sin CHECK |
| `gastos_del_mes.gasto_id`, `periodo`, `monto` | `monthly_expenses.expense_id`, `period` (`AAAA-MM`), `amount` | único por gasto y mes |
| `invoices.invoice_id`, `orderSales_id`, `busines_id`, `payments_id` | `invoices.id`, `sale_id`, `business_id`, `payment_id` | alias (`Invoice`); un comprobante por venta |
| `invoices.descuento`, `domicilio`, `domiciliary_fee`, `state` | `discount`, `delivery_fee`, `courier_fee`, `status` | anular = `status 0` + `void_*`, nunca borrar |
| `invoices.snapshot` (JSON) | `snapshot` jsonb | dirección de `sale_addresses`, renglones de `sale_items`, NIT de `organizations` |
| `ventas_mostrador*`, `rol`, `area_module` (modelos sueltos) | — / `roles` + `user_roles` / `area_modules` | los modelos sueltos se borraron |

## Mercadeo, columna a columna (VERIFIED, módulo 3.8)

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| `promotions.promotion_id`, `busines_id`, `code_promotions`, `max_usos`, `state` | `promotions.id`, `business_id`, `promotion_code`, `max_uses`, `status` | alias (`NombresDeAntes`) |
| `promotions.tipo` (`ninguno`, `porcentaje`, `nxm`), `lleva`, `paga` | `type` (`none`, `percentage`, `buy_x_pay_y`), `buy_quantity`, `pay_quantity` | la API sigue en español |
| `promotions.percentage_discount` (fracción, 0.20) | `percentage_discount` (0–100, 20.00) | el modelo convierte; migrar ×100 |
| `promotions.usos`, `coupons.uses_count` (contadores) | calculados de `sale_discounts` de ventas no canceladas | igual que `guard_sale_discount` |
| `promotion_products.products_id` | `promotion_products.product_id` | |
| `orders_promotions` | `sale_discounts` (`type = promotion`, `funding_source = business`) | cancelar devuelve el uso solo |
| `coupon_redemptions(user_id, order_id, discount, state)` | `sale_discounts` (`type = coupon`) + `sales.buyer_id` → `buyers.user_id` | canjes del panel: `order_id` = `sale_id`, `discount` = `amount` |
| cupón con `advertiser_id` | `funding_source = advertiser` + `sale_discounts.advertiser_id` | antes `platform` |
| cupón con `business_id` (sin anunciante) / sin ninguno | `funding_source = business` / `platform` | el corte resta solo `business` (ADR-009 hecho 40) |
| `advertisers.state`, `ad_campaigns.state`, `banners.state`, `featured_businesses.state`, `push_campaigns.state` | `status` | -1 = retirado (cupones, banners, anunciantes) |
| `banner_events.day` | `banner_events.event_date` | |
| segmentos del push: `user.rol`, `user_address`, `buyer_complex`, `orderssales` | `RolesDelUsuario::sqlDelRol`, `user_addresses`, `complex_unit_memberships`, `PedidosComoAntes` | |
| `business_user_affiliations` (destinatarios de la promoción) | `business_customers` + `users.status = 1` sin `deleted_at` | |

## Panel, reportes e inversionista, columna a columna (VERIFIED, módulo 3.8)

| Hoy (MySQL) | V3 | Nota |
|---|---|---|
| panel `orderssales` (lista y detalle) | `PedidosComoAntes` + último pago + `sale_items` | `payment_state`, `pickup`, `weighing_state`, `paid` calculados en SQL |
| `payments.subtotal`, `total`, `domicilio`, `domiciliary_fee` (panel) | `sales.subtotal`, `total`, `delivery_fee`, `courier_fee` | lo recaudado con `payments.amount` |
| `payments.status` (panel) | `succeeded` → `approved`, `failed` → `rejected`, `cancelled`, resto `pending` | efectivo sin `provider` sale `cash` |
| `payments.refund_status` (panel) | última fila de `payment_refunds` | claves nuevas `refund_id`, `refund_status` |
| devolución hecha a mano | `payment_refunds.status = succeeded`, `confirmed_at`, `provider_refund_id = manual:<soporte>` | sale `devuelta` |
| `domiciliary.available`, `state`; `user.state` | `couriers.is_available`, `status`; `users.status` | |
| `business_domiciliary`, `domiciliary_reviews` (panel) | `business_couriers` activos, `courier_reviews` | |
| `audits` | `audit.audits` | el runtime no la lee: el panel responde `unavailable`; la poda no corre (inmutable) |
| borrar `user` (+ `buyer`) | `users` anonimizado, `status = 0`, `deleted_at`; perfiles y membresías apagados | ADR-009 hecho 16 |
| `orderssales_detail.amount × unit_price` (reportes) | `sale_items.line_total`; unidades = `quantity` (1 si es pesado) | |
| `category`, `category_business`, `business.type` (reportes) | `categories`, `business_categories`, `businesses.business_category_id` | alias `busines_id`, `type_name` |
| Excel financiero `payments.payment_date`, `total` | último `paid_at` `succeeded`; `v_sale_payment_totals.net_paid` | `CobrosDeLosPedidos` |
| «Pagos a negocios» | `payouts` `paid` de cortes `business` | |
| inversionista `user.rol`, `buyer_complex`, `user_address`, `business_domiciliary` | `sqlDelRol`, `complex_unit_memberships`, `user_addresses`, `business_couriers` | |
| `products_business.price` (lo más vendido) | `business_products.price × factor` (500 en la libra) | |
| `orderssales_detail` (`sold` del panel de productos) | `sale_items` sin borradores | |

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
