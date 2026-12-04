# ADR-002: Identidad en la V3 — el rol de la app se calcula, el admin son dos roles

- **Status:** approved
- **Date:** 2026-12-01
- **Owner/approver:** dueño del producto
- **Related change/ticket:** módulo 3.1 (rama `v3/postgres`)
- **Review date:** al pasar el módulo de negocios (3.2)

## Context

- VERIFIED: hoy `user.rol` es un número único (1 comprador, 2 negocio, 3 domiciliario, 4 admin,
  5 dueño de conjunto, 6 celador, 7 inversionista). Lo leen 24 archivos y la app decide sus
  pantallas con él.
- VERIFIED: la V3 no tiene `rol` ni `access_level`. Los roles se asignan por ámbito: `user_roles`
  (plataforma), `business_memberships` (negocio) y `complex_role_memberships` (conjunto).
- VERIFIED: Spatie Permission está instalado, pero ningún código lo usa (cero llamadas a
  `hasRole` o `assignRole`), y sus tablas no existen en la V3.
- VERIFIED: la V3 guarda el token de verificación del correo como huella
  (`email_verification_token_hash`).

## Decision

1. **El `rol` de la app se calcula de los roles V3** y la API lo sigue entregando igual:

   | rol | Origen en la V3 |
   |---|---|
   | 1 comprador | `user_roles` → `buyer` (plataforma) |
   | 2 negocio | `business_memberships` activa → `owner` (negocio) |
   | 3 domiciliario | `user_roles` → `courier` (plataforma) |
   | 4 admin | `user_roles` → `admin_gestor` o `admin_consulta` (plataforma) |
   | 5 dueño de conjunto | `complex_role_memberships` activa → `complex_admin` (conjunto) |
   | 6 celador | `complex_role_memberships` activa → `guard` (conjunto) |
   | 7 inversionista | `user_roles` → `investor` (plataforma) |

   Si una persona tiene varios, gana el de más alcance: 4 > 7 > 5 > 6 > 2 > 3 > 1. Asignar un rol
   escribe en la tabla que corresponde; el catálogo `roles` lo siembra una migración y el runtime
   no lo puede cambiar.
2. **El nivel del admin son dos roles de plataforma**, `admin_gestor` y `admin_consulta`. El área
   se queda en `users.area_id`, así que el panel ve lo mismo que hoy.
3. **El token de verificación se guarda como huella** (SHA-256). El correo que recibe la persona
   no cambia; al verificar se compara la huella.
4. **El código V3 vive en la rama de integración `v3/postgres`.** Cada módulo llega en un PR a
   esa rama con su CI sobre PostgreSQL; Devs se fusiona en ella seguido y al final hay un solo
   corte a Devs.
5. **Spatie Permission sale del modelo `User`** en la rama V3, porque no se usa y sus tablas no
   existen.
   Antes del corte también sale el paquete (`composer remove spatie/laravel-permission`), su
   `config/permission.php` (apuntaba a tablas de MySQL y a un modelo `Rol` que ya no existe) y las
   cuatro semillas de permisos de MySQL. La migración de MySQL que crea sus tablas se queda como
   historia de `Devs`: en la V3 no corre.

## Consequences and risks

- `users.id` reemplaza a `user.user_id`. Para no romper la API, el modelo expone `user_id` como
  alias de lectura.
- En la rama V3, las pruebas de los módulos que aún no se pasaron no corren sobre PostgreSQL: la
  CI de esa rama corre solo las de los módulos ya pasados. SQLite y MySQL siguen protegiendo a
  Devs.
- Una persona podrá tener varios roles más adelante. Hoy la app sigue viendo uno solo.

### Hechos que salieron al implementarlo (aprobados por el dueño el 2026-12-01)

- VERIFIED: la V3 tenía `areas` pero no qué módulo del panel ve cada una (`area_module`). Sin eso
  el panel quedaba cerrado para toda área que no fuera la de sistema. Se añadió
  `app.area_modules` con su migración ([MR-20261201_002](../migraciones/MR-20261201_002-identidad.md)).
- VERIFIED: una cuenta de negocio sin negocio vinculado no tiene fila en `business_memberships`,
  así que su `rol` sale `null` hasta que se le vincule uno (antes era 2 desde el alta).
  El dueño decidió dejarlo así: sin tienda no hay rol de negocio. El módulo 3.2 debe revisar que
  la app y el alta de tienda manejen ese `rol` vacío.
- VERIFIED: Laravel escribe las fechas sin zona y en la hora de la app (`America/Bogota`); con la
  sesión en UTC quedaban corridas cinco horas y el enlace del correo nacía vencido. La conexión
  `pgsql_v3` usa ahora la zona de la app; las columnas siguen siendo `timestamptz`.
- El token del correo se deriva de la clave de la app y del vencimiento (HMAC), y en la base solo
  queda su huella: así reenviar el correo manda el mismo enlace mientras siga vigente, como hoy.
- Cambiar el rol desde el panel deja a la persona con un solo rol de plataforma, como hoy.
- Los listados del panel buscan sin distinguir mayúsculas (`ilike` en PostgreSQL), como hoy.

## Validation and rollback/recovery

- Pruebas Pest sobre `vecipaya_v3_test`: registro, inicio de sesión de los siete roles, cálculo del
  `rol`, verificación del correo con huella y cambio de rol desde el panel.
- Recuperación: el módulo vive en `v3/postgres`; Devs y producción no cambian.

## Standard exception (if any)

Ninguna.
