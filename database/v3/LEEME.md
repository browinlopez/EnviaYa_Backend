# Base V3 en PostgreSQL

La base nueva de VeciPa'Ya: 143 tablas en los esquemas `app` y `audit`. Por ahora solo se usa
en local; la app y el panel siguen sobre MySQL hasta que cada módulo pase a la V3
(ver [`docs/bd-v3/`](../../docs/bd-v3/)).

## Levantarla en tu máquina

1. Docker Desktop abierto.
2. En tu `.env`, las variables `DB_V3_*` de `.env.example` con claves tuyas (largas y al azar).
3. Desde la raíz del backend:

   ```powershell
   powershell -ExecutionPolicy Bypass -File scripts/v3-local.ps1
   ```

El script se puede correr las veces que quieras. Crea el contenedor `vecipaya-pg`
(PostgreSQL 16 en `127.0.0.1:5434`, volumen `vecipaya-pgdata`), los dos roles, las bases
`vecipaya_v3` y `vecipaya_v3_test`, aplica las migraciones, carga los catálogos y corre las
pruebas de integridad.

## Pruebas y cuentas de prueba

- Las pruebas de los módulos ya pasados corren sobre `vecipaya_v3_test`, cada una en una
  transacción que se deshace: `vendor/bin/pest -c phpunit.v3.xml` (carpeta `tests/V3`).
- Una cuenta por rol en `vecipaya_v3`: define `V3_CLAVE_DE_PRUEBA` solo en tu sesión y corre
  `php artisan v3:cuentas-de-prueba`. Los correos son `*@vecipaya.test`; la clave no se guarda
  en ningún archivo. Se puede repetir: repone las mismas siete cuentas, la «Tienda de prueba» (en
  Bogotá, tipo 1) de `negocio@vecipaya.test` y su domiciliario vinculado. La tienda trae doce
  productos (por unidad, kilo, libra y litro; la leche con vencimiento) con su saldo inicial como
  movimientos de apertura del kardex; repetirlo deja el mismo saldo.
- Para levantar la app sobre la V3: `DB_CONNECTION=pgsql_v3` y `AUDIT_TABLE=audit.audits`.

## Qué hay aquí

| Archivo | Para qué |
|---|---|
| `schema_full.sql` | El esquema V3 entregado, con los tres ajustes de [CAMBIOS](../../docs/bd-v3/CAMBIOS-AL-ESQUEMA.md). Lo aplica la migración `database/migrations_v3/…_crear_esquema_v3.php`. |
| `aprovisionar.sql` | Roles y base; lo corre el superusuario. |
| `semilla_referencia.sql` | Países, departamentos, municipios, medios y formas de pago, documentos, alias de dirección y tipos de negocio. Sin datos personales. |
| `integridad.sql` | 63 casos: lo que la base debe rechazar y lo que debe aceptar, también con el rol de la app. |

## Dos roles, dos conexiones

- `pgsql_v3_migrador` (`vecipaya_migrador`): dueño del esquema. Solo para migrar.
- `pgsql_v3` (`vecipaya_app`): con el que entra la app. No escribe saldos de inventario,
  historial de estados, precios históricos, catálogo de roles ni borra auditoría. Solo borra en
  las tablas donde el código borra ([MR-20261203_016](../../docs/bd-v3/migraciones/MR-20261203_016-borrar-solo-donde-la-app-borra.md)): nunca dinero, papeles ni historial.

Para cambiar el esquema: una migración nueva en `database/migrations_v3/` con su
[MIGRATION_REVIEW](../../docs/database-standards/templates/MIGRATION_REVIEW.md). Nunca SQL a mano
ni editar una migración ya aplicada.
- Para pasar los datos de MySQL a una V3 nueva: [`docs/bd-v3/MIGRACION-DE-DATOS.md`](../../docs/bd-v3/MIGRACION-DE-DATOS.md) (`v3:migrar-datos`).
