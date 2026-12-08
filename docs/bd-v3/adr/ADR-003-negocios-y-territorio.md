# ADR-003: Negocios y territorio en la V3

- **Status:** approved
- **Date:** 2026-12-01
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.2 (rama `v3/postgres`)
- **Review date:** al pasar el módulo de catálogo (3.3)

## Context

- VERIFIED: hoy `business` guarda el NIT y la razón social (opcionales) en el mismo local. En la V3
  todo `businesses` exige `organization_id` (`organizations`: `legal_name`, `tax_id`, `country_id`).
- VERIFIED: `business_user_affiliations` guarda los vecinos afiliados como clientes de una tienda
  (tope de 3). De eso dependen el crédito y la lista de clientes. La V3 no tiene tabla para esto:
  `business_memberships` es para empleados con rol y `business_user_favorites` solo para favoritos.
- VERIFIED: `user_address` guarda la torre y el apartamento como texto. La V3 exige que una
  dirección con `complex_id` traiga `complex_unit_id` (CHECK en los dos sentidos).
- VERIFIED: `business_hours` está vacía en producción y ningún código la lee, así que no hay nada
  que pasar a `business_hour_intervals`.
- ADR-002: una cuenta de negocio sin tienda vinculada no tiene `rol`.

## Decision

1. **Una organización por negocio.** Al crear un negocio se crea su organización, con la razón
   social y el NIT si existen; si no, `legal_name` toma el nombre del negocio, en el país
   Colombia. La API sigue mostrando `NIT` y `razonSocial_DCD` como hoy, leídos de la organización.
2. **Tabla nueva `app.business_customers`** para los afiliados: negocio, usuario y fecha, con
   UNIQUE `(business_id, user_id)` y FK compuestas. El tope de 3 sigue en el backend. Se crea con
   una migración V3 y su MIGRATION_REVIEW.
3. **Torre y apartamento se buscan o se crean** dentro del conjunto al guardar una dirección. El
   texto se normaliza: «T2», «Torre 2» y «torre 2» son la misma torre. La app sigue mandando
   texto.
4. **Al crear un negocio, su dueño recibe la membresía `owner`.** Así el `rol` 2 aparece en cuanto
   hay tienda, y una cuenta de negocio sin tienda queda sin `rol` (ADR-002).
5. Moneda `COP` y zona `America/Bogota` por defecto en cada negocio.

## Consequences and risks

- `business.busines_id` pasa a `businesses.id`. La API conserva `busines_id` como alias de lectura.
- `business_domiciliary` pasa a `business_couriers` y `owner_busines` a `business_owners`.
- La app debe soportar `rol` vacío en una cuenta de negocio sin tienda. Se comprueba en este módulo.

### Hechos que salieron al implementarlo (aprobados por el dueño el 2026-12-01)

- VERIFIED: `organizations` tiene `UNIQUE (country_id, tax_id)`. Dos locales con el mismo NIT no
  pueden tener cada uno su organización con ese NIT. Se implementó que **compartan** la
  organización (son la misma persona jurídica); un local sin NIT o con NIT propio sigue con la
  suya. Alternativa: rechazar el segundo NIT con 422.
- VERIFIED: la API mostraba `razonSocial_DCD` nulo cuando no había razón social. Como
  `legal_name` es obligatorio y toma el nombre del negocio, la API devuelve `null` cuando
  `legal_name` es igual al nombre; si se renombra el negocio, esa razón social por defecto lo sigue.
- «FK compuestas» de `business_customers`: la tabla no tiene una columna de tenant con la que
  emparejarlas, así que quedaron dos FK simples (a `businesses` y a `users`) más el UNIQUE
  `(business_id, user_id)` ([MR-20261201_003](../migraciones/MR-20261201_003-negocios.md)).
- VERIFIED: ninguna ruta de alta de negocio (`POST /businesses/store`, `POST /admin/businesses`)
  recibe el dueño. La membresía `owner` y `business_owners` se escriben al **vincular** el dueño
  (Catálogo → Propietarios, `owner_ids`, `negocio:tendero`), siempre juntas.
- Quién administra un negocio (`NegocioDelUsuario`, puerta `negocio`, `X-Negocio`) se lee de la
  membresía `owner` activa, la misma que da el rol 2; `business_owners` alimenta `owner.businesses`.
- VERIFIED: con conjunto, la V3 exige la unidad (CHECK). Guardar una dirección con `complex_id`
  sin torre o apartamento ahora responde 422 (antes se guardaba). La API devuelve la torre y el
  apartamento normalizados (`2`, `502B`), no el texto tecleado; la app ya pinta «Torre {tower}».
- `buyer_complex` no pasa en este módulo (es de conjuntos): el registro y las direcciones guardan
  el conjunto en la dirección y en `buyers.is_complex_resident`.
- VERIFIED (app móvil, solo lectura): con `rol` nulo la app no deja entrar. `esRolDeLaApp` exige
  1, 2 o 3; el login cierra la sesión y muestra «Esta cuenta es del panel», un mensaje que habla
  de cuentas de conjunto e inversionistas y no de una tienda sin vincular. No revienta. La app no
  tiene alta de tienda: el dueño queda bloqueado hasta que el equipo le vincule una.
- Aprobado también: el rol 5 se llama `dueno_conjunto`. La app mostrará un mensaje claro con botón
  de soporte a la cuenta de negocio sin tienda (PR de la app, antes del corte).

### Afiliación por ubicación (regla del dueño, aprobada el 2026-12-04)

Pedido del dueño: «que tome la ubicación de la persona, y las tiendas alrededor en base a eso es que si
se puede afiliar o no». Reemplaza el «tres por tipo en cualquier parte» de la decisión 2.

- **Alrededor = la tienda llega a la dirección.** El mismo criterio que el listado (`in_range`) y que
  crear el pedido: `TarifaPorDistancia::kilometros()` + `reparteHasta()` (línea recta hasta
  `operacion.radio_maximo_km`; en 0 no hay límite; sin coordenadas se deja pasar).
- **Desde qué dirección.** Si la app manda `address_id` (la dirección elegida) se usa solo esa. Si no,
  vale cualquier dirección guardada activa a la que llegue la tienda, la más cercana con cupo primero.
  Sin direcciones guardadas, ver «Afiliación sin dirección guardada» abajo. Un `address_id` que no es
  una dirección activa de la persona responde `sin_direccion` («Esa dirección ya no está guardada…»).
- **Tres por tipo alrededor de cada dirección.** Para la dirección D se cuentan las afiliaciones del
  mismo tipo cuya tienda llega a D, se hayan hecho desde donde se hayan hecho. Una tienda que cubre dos
  direcciones cercanas cuenta en las dos, así que no se duplican cupos; Casa y Trabajo lejos dan tres
  por tipo alrededor de cada una.
- **Lo de antes se respeta.** No se borra ninguna afiliación; las que quedan lejos no ocupan cupo.
  Retirar una dirección libera sus cupos y no desafilia a nadie.
- **El dueño de negocio** (`toggleBusinesses`, `AfiliationUser`, `POST /v1/negocio/clientes/{id}`) sigue
  la misma regla con las direcciones del cliente: al menos una debe estar cubierta.
- `business_customers.address_id` guarda la dirección desde la que se hizo (nula en las de antes),
  [MR-20261204_020](../migraciones/MR-20261204_020-la-afiliacion-recuerda-desde-donde.md). El 422 trae
  `reason` (`fuera_de_cobertura`, `tope_por_tipo`, `sin_direccion`) y un `message` en palabras sencillas.

### Afiliación sin dirección guardada (decisión del dueño, aprobada el 2026-12-05)

Sirve sobre todo al cliente que el dueño de negocio afilia por teléfono y que todavía no tiene dirección.

- **Se permite afiliar sin dirección guardada activa.** La afiliación queda con `address_id` nulo.
- **Mientras no tenga dirección, el tope de tres por tipo es global:** cuentan todas sus afiliaciones de
  ese tipo, estén donde estén. Pasado el tope, `422` con `reason: tope_por_tipo` y
  «Ya tienes 3 tiendas afiliadas.» / «Este cliente ya tiene 3 tiendas afiliadas.».
- **Al guardar una dirección vuelve la regla por ubicación** de arriba; las afiliaciones hechas sin
  dirección se respetan y solo ocupan cupo donde la tienda llega.
- Ya no se responde «Para afiliarte, primero guarda la dirección…» en ningún caso.

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`: crear un negocio (con y sin NIT), listar negocios cercanos
  y por tipo, ficha de la tienda, favoritos, calificaciones, afiliación por ubicación con su tope, direcciones
  con y sin conjunto, membresía del dueño y `rol`.
- Recuperación: todo vive en la rama `v3/postgres`.

## Standard exception (if any)

Ninguna.
