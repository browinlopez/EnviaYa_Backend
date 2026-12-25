# Base V3 en PostgreSQL

La base de VeciPa'Ya, y la única del backend: 172 tablas en los esquemas `app` y `audit`, con las
62 migraciones de `database/migrations_v3/` (medido el 2026-12-24 en una base vacía). MySQL se retiró
del código en el PR #188, que también dice que producción ya corría sobre la V3. Las decisiones están
en [`docs/bd-v3/`](../../docs/bd-v3/).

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
  transacción que se deshace: `vendor/bin/pest --configuration=phpunit.v3.xml` (carpeta `tests/V3`).
- Una cuenta por rol en `vecipaya_v3`: define `V3_CLAVE_DE_PRUEBA` solo en tu sesión y corre
  `php artisan v3:cuentas-de-prueba`. Los correos son `*@vecipaya.test`; la clave no se guarda
  en ningún archivo. Se puede repetir: repone las mismas siete cuentas, la «Tienda de prueba» (en
  Bogotá, tipo 1) de `negocio@vecipaya.test` y su domiciliario vinculado. La tienda trae doce
  productos (por unidad, kilo, libra y litro; la leche con vencimiento) con su saldo inicial como
  movimientos de apertura del kardex; repetirlo deja el mismo saldo.
- El `.env` necesita `DB_CONNECTION=pgsql_v3` y `AUDIT_TABLE=audit.audits`; la segunda viene comentada en
  `.env.example`.

## Qué hay aquí

| Archivo | Para qué |
|---|---|
| `schema_full.sql` | El esquema V3 entregado (143 tablas), con los tres ajustes de [CAMBIOS](../../docs/bd-v3/CAMBIOS-AL-ESQUEMA.md). Lo aplica la migración `database/migrations_v3/…_crear_esquema_v3.php`. |
| `aprovisionar.sql` | Roles (migrador, runtime, lector de auditoría y, opcionales, respaldo y restauración) y base; lo corre el superusuario. |
| `semilla_referencia.sql` | Países, departamentos, municipios, medios y formas de pago, documentos, alias de dirección y tipos de negocio. Sin datos personales. |
| `integridad.sql` | 87 casos (pasan todos, 2026-12-24): lo que la base debe rechazar y lo que debe aceptar, también con el rol de la app. |

## Tres conexiones y un rol sin login

- `pgsql_v3_migrador` (`vecipaya_migrador`): dueño del esquema. Solo para migrar.
- `pgsql_v3_respaldo` (`vecipaya_respaldo`): solo lectura de `app` y `audit`, para el `pg_dump` del
  respaldo nocturno (`backup:run` la usa sola cuando `DB_CONNECTION=pgsql_v3`). Lo crea
  `aprovisionar.sql` si recibe `-v respaldo=… -v respaldo_clave=…`, con `SELECT` sobre lo que existe y
  privilegios por defecto para lo que creen las migraciones del migrador; se puede repetir. En local,
  `v3-local.ps1` lo crea si el `.env` trae `DB_V3_BACKUP_PASSWORD`. El volcado va en formato propio de
  `pg_dump` (`.dump`): la copia diaria y la horaria (`respaldos:horario`) se restauran con `pg_restore`
  ([`docs/RESTAURAR-LA-BASE.md`](../../docs/RESTAURAR-LA-BASE.md)). La prueba mensual
  (`respaldos:probar-restauracion`) entra con `vecipaya_restauracion` (`CREATEDB`), que
  `aprovisionar.sql` crea si recibe `-v restauracion=… -v restauracion_clave=…`.
- `pgsql_v3` (`vecipaya_app`): con el que entra la app. No escribe saldos de inventario,
  historial de estados, precios históricos, catálogo de roles ni borra auditoría (solo poda la de más de dos años con
  `audit.prune_audits`, [MR-20261205_024](../../docs/bd-v3/migraciones/MR-20261205_024-poda-de-la-auditoria-a-dos-anos.md)). La auditoría la lee
  solo por la vista `audit.audits_panel`, sin valores sensibles, porque es miembro de
  `vecipaya_lector_auditoria` (sin login; lo crea `aprovisionar.sql`,
  [MR-20261203_019](../../docs/bd-v3/migraciones/MR-20261203_019-auditoria-de-solo-lectura-para-el-panel.md)). Solo borra en
  las tablas donde el código borra ([MR-20261203_016](../../docs/bd-v3/migraciones/MR-20261203_016-borrar-solo-donde-la-app-borra.md)): nunca dinero, papeles ni historial.

Para cambiar el esquema: una migración nueva en `database/migrations_v3/` con su
[MIGRATION_REVIEW](../../docs/database-standards/templates/MIGRATION_REVIEW.md). Nunca SQL a mano
ni editar una migración ya aplicada.
- La migración de datos desde MySQL ya se hizo y su herramienta se retiró con MySQL (diciembre de 2026); el relato queda en [`docs/bd-v3/MIGRACION-DE-DATOS.md`](../../docs/bd-v3/MIGRACION-DE-DATOS.md).

## En el contenedor

La imagen trae `pdo_pgsql` y el cliente de PostgreSQL 18 (`pg_dump`, `psql`): el 16 se niega contra un servidor 18 —«aborting because of server version mismatch»— y el 18 sirve contra los dos. Con
`DB_CONNECTION=pgsql_v3`, `docker/entrypoint.sh` espera a la V3 con el rol de runtime y la API migra solo
`database/migrations_v3` con `pgsql_v3_migrador`, y solo si tiene `DB_V3_MIGRATOR_PASSWORD`; nunca migra con el runtime. Variables: las `DB_V3_*` del runtime, `DB_V3_BACKUP_USERNAME`,
`DB_V3_BACKUP_PASSWORD`, opcionales `DB_V3_MIGRATOR_USERNAME`, `DB_V3_MIGRATOR_PASSWORD` y
`DB_V3_DUMP_BINARY_PATH`. El orden que se planeó para el corte está en
[CHECKLIST-DEL-CORTE](../../docs/bd-v3/CHECKLIST-DEL-CORTE.md).
