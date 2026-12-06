# Restaurar la base de datos de producción

> **Objetivo decidido por el dueño (2026-12-05): RPO ≤ 1 hora y RTO ≤ 2 horas.**
> Se pierde como mucho la última hora de datos y la plataforma vuelve en menos de dos horas.

Este documento es para el día malo: la base se dañó, se borró algo o se perdió el servidor. Sigue los
pasos en orden y anota la hora de cada uno. Hay una sección para **MySQL** (lo que corre hoy, rama
`Devs`) y otra para **PostgreSQL V3** (después del corte).

## Qué copias hay y dónde están

| Copia | Cuándo | Qué lleva | Carpeta en el bucket de respaldos | Se guardan |
|---|---|---|---|---|
| Diaria completa (`backup:run`) | 02:30 hora de Colombia | base de datos + archivos del proyecto | `<APP_NAME>/` (hoy `VeciPa'Ya/`) | 7 días todas, luego 1 por día 16 días, 1 por semana 8 semanas, 1 por mes 4 meses, 1 por año 2 años |
| Horaria (`respaldos:horario`) | cada hora, en el minuto 15 | solo la base de datos | `<APP_NAME>-horario/` | 48 horas |

- El bucket es el de `R2_BACKUP_BUCKET` (por omisión `vecipaya-respaldos`) en Cloudflare R2: **fuera del
  servidor**. Nunca el bucket de medios (`r2`), que es público.
- Cada copia es un `.zip` cifrado con AES-256 con la clave `BACKUP_ARCHIVE_PASSWORD`. **Sin esa clave la copia
  no sirve**: debe estar guardada también fuera del servidor (gestor de contraseñas del equipo).
- El nombre del archivo es la fecha en UTC: `2026-12-05-14-15-02.zip` es de las 09:15 en Colombia.
- Dentro del zip, el volcado está en `db-dumps/`: `mysql-<base>.sql` en MySQL y
  `postgresql-<base>.dump` en la V3 (formato propio de `pg_dump`).
- Una vez al mes `respaldos:probar-restauracion` restaura la última copia en una base desechable, la revisa,
  la borra y manda el resultado a `ALERTAS_CORREO`. Si el último correo dice «FALLÓ», arreglar eso es lo
  primero.

## Antes de empezar (10 minutos)

1. **Avisar al equipo** y anotar la hora del incidente. Decidir a qué momento se vuelve: normalmente la
   última copia horaria **anterior** al daño (si alguien borró datos a las 10:40, la de las 10:15).
2. **Parar las escrituras** para que nada escriba sobre una base a medias:
   - Mantenimiento de la app desde el panel, o `php artisan down` en el contenedor de la API.
   - Parar los contenedores de la cola (`queue:work`) y del planificador (`schedule:run`).
3. **No tocar la base dañada.** Se restaura en una base nueva y solo se cambia cuando esté revisada. La
   dañada se conserva hasta cerrar el incidente: puede hacer falta sacar algo de ella.
4. Tener a mano: las credenciales del bucket de respaldos (`R2_BACKUP_*`), `BACKUP_ARCHIVE_PASSWORD` y las
   credenciales de administrador de la base.

## 1. Bajar la copia (15 minutos)

Desde el contenedor de la API (tiene Laravel y las credenciales del bucket):

```bash
php artisan backup:list            # las copias diarias, con fecha y tamaño
```

Para ver las horarias y bajar una, con cualquier cliente S3 (aquí `aws`; también sirve `rclone`):

```bash
export AWS_ACCESS_KEY_ID=… AWS_SECRET_ACCESS_KEY=…   # R2_BACKUP_ACCESS_KEY_ID / _SECRET_ACCESS_KEY
aws s3 ls  "s3://vecipaya-respaldos/VeciPa'Ya-horario/" --endpoint-url "$R2_BACKUP_ENDPOINT"
aws s3 cp  "s3://vecipaya-respaldos/VeciPa'Ya-horario/2026-12-05-14-15-02.zip" /tmp/restaurar/copia.zip \
    --endpoint-url "$R2_BACKUP_ENDPOINT"
```

Extraer el volcado (el `unzip` de Linux no abre AES-256; `7z` sí):

```bash
cd /tmp/restaurar && 7z x copia.zip -p"$BACKUP_ARCHIVE_PASSWORD" 'db-dumps/*'
ls -lh db-dumps/
```

**Comprobar la copia antes de usarla** (restaura en una base desechable, revisa tablas, dinero y huérfanos,
y la borra; no toca la base viva):

```bash
php artisan respaldos:probar-restauracion --archivo=/tmp/restaurar/copia.zip --sin-correo
```

## 2a. MySQL (rama `Devs`, hoy) — 45 minutos

```bash
# 1) Base nueva, al lado de la dañada.
mysql -h "$DB_HOST" -u root -p -e "CREATE DATABASE vecipaya_restaurada CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  GRANT ALL ON vecipaya_restaurada.* TO '$DB_USERNAME'@'%';"

# 2) Cargar el volcado (unos minutos por GB).
mysql -h "$DB_HOST" -u root -p vecipaya_restaurada < db-dumps/mysql-*.sql

# 3) Revisar: las tablas de dinero tienen filas y la última venta es de la hora esperada.
mysql -h "$DB_HOST" -u root -p vecipaya_restaurada -e "
  SELECT COUNT(*) FROM orderssales; SELECT MAX(created_at) FROM orderssales;
  SELECT COUNT(*) FROM payments; SELECT COUNT(*) FROM settlements; SELECT MAX(batch) FROM migrations;"
```

4) Cambiar la app a la base restaurada: `DB_DATABASE=vecipaya_restaurada` en el entorno del servidor (o
renombrar las bases) y reiniciar los contenedores de la API, la cola y el planificador. La API corre
`migrate --force` al arrancar: si la copia es de antes de un despliegue con migraciones, las aplica.

## 2b. PostgreSQL V3 (después del corte) — 45 minutos

El volcado lleva los esquemas `app` y `audit` con sus dueños y permisos. Se restaura con el
**superusuario**, que conserva los dueños (`vecipaya_migrador`) y los permisos de `vecipaya_app`,
`vecipaya_lector_auditoria` y `vecipaya_respaldo` (los roles ya existen en el servidor).

```bash
# 1) Base nueva, vacía (sin los esquemas: los trae el volcado).
psql -h "$DB_V3_HOST" -p "$DB_V3_PORT" -U postgres -c "CREATE DATABASE vecipaya_v3_restaurada
  OWNER vecipaya_migrador ENCODING 'UTF8' TEMPLATE template0"
psql -h "$DB_V3_HOST" -p "$DB_V3_PORT" -U postgres -c "ALTER DATABASE vecipaya_v3_restaurada SET timezone TO 'UTC';
  REVOKE ALL ON DATABASE vecipaya_v3_restaurada FROM PUBLIC;
  GRANT CONNECT ON DATABASE vecipaya_v3_restaurada TO vecipaya_app, vecipaya_respaldo;"

# 2) Restaurar en paralelo (-j 4) y parar en el primer error.
pg_restore -h "$DB_V3_HOST" -p "$DB_V3_PORT" -U postgres -d vecipaya_v3_restaurada \
  --exit-on-error -j 4 db-dumps/postgresql-*.dump

# 3) Permisos por defecto del rol de respaldo (idempotente; mismas claves que el entorno).
psql -X -v ON_ERROR_STOP=1 -h "$DB_V3_HOST" -p "$DB_V3_PORT" -U postgres -v base=vecipaya_v3_restaurada \
  -v migrador=vecipaya_migrador -v migrador_clave="$DB_V3_MIGRATOR_PASSWORD" \
  -v runtime=vecipaya_app -v runtime_clave="$DB_V3_PASSWORD" \
  -v respaldo=vecipaya_respaldo -v respaldo_clave="$DB_V3_BACKUP_PASSWORD" -f database/v3/aprovisionar.sql

# 4) Revisar: las reglas de la base siguen en pie (todo se deshace al final) y el dinero está.
psql -X -v ON_ERROR_STOP=1 -h "$DB_V3_HOST" -p "$DB_V3_PORT" -U postgres -d vecipaya_v3_restaurada \
  -f database/v3/integridad.sql
psql -h "$DB_V3_HOST" -p "$DB_V3_PORT" -U postgres -d vecipaya_v3_restaurada -c "
  SELECT count(*), max(created_at) FROM app.sales; SELECT count(*) FROM app.payments;
  SELECT count(*) FROM app.settlements; SELECT max(batch) FROM app.migrations;"
```

5) Cambiar: con la API, la cola y el planificador parados,

```sql
ALTER DATABASE vecipaya_v3 RENAME TO vecipaya_v3_danada;
ALTER DATABASE vecipaya_v3_restaurada RENAME TO vecipaya_v3;
```

y arrancar los contenedores. Así no cambia ninguna variable de entorno.

## 3. Volver a abrir (20 minutos)

1. `php artisan config:comprobar` y `php artisan bold:comprobar`.
2. Arrancar la cola y el planificador; `php artisan alertas:revisar` debe decir «bien» en todo (o avisar de
   lo que falte).
3. `php artisan up` o quitar el mantenimiento desde el panel.
4. Probar un pedido de punta a punta con la cuenta de prueba.

## 4. Lo que se perdió entre la copia y el incidente

La copia horaria deja fuera como mucho una hora. Lo que importa recuperar es el **dinero**:

- **Pagos en línea:** en el panel de Bold, los cobros aprobados desde la hora de la copia. Cada uno trae la
  referencia del pedido; cruzarlos con `payments` y registrar a mano los que falten. Los avisos de Bold que
  lleguen después se aplican solos si el pedido existe.
- **Ventas de mostrador y efectivo:** pedir a cada negocio con ventas en esa hora que las vuelva a registrar.
- **Liquidaciones y giros:** revisar en el panel las del día; un giro hecho por transferencia queda en el
  banco aunque no esté en la base.
- Si la base dañada sigue legible, sacar de ella las filas de esa hora antes de borrarla.

## Presupuesto de tiempo (RTO 2 horas)

| Paso | Tiempo |
|---|---|
| Decidir, avisar y parar escrituras | 10 min |
| Bajar, extraer y comprobar la copia | 15 min |
| Restaurar y revisar | 45 min |
| Cambiar y volver a abrir | 20 min |
| **Total** | **1 h 30 min**, con 30 minutos de margen |

La prueba mensual informa cuánto tardó la descarga más la restauración: si se acerca a una hora, avisar al
dueño para revisar este presupuesto.

## Lo que el servidor necesita para que todo esto funcione

- `BACKUP_DISK=r2_respaldos`, las `R2_BACKUP_*` y `BACKUP_ARCHIVE_PASSWORD` (guardada también fuera).
- `ALERTAS_CORREO` con el correo del equipo.
- El contenedor del planificador corriendo (`schedule:run`): de él dependen las copias, la prueba mensual y
  las alertas.
- Para la prueba mensual, un usuario con permiso de crear y borrar **solo** las bases
  `restauracion_prueba_*`, en `RESTAURACION_DB_USERNAME` y `RESTAURACION_DB_PASSWORD`:
  - MySQL: ``GRANT ALL ON `restauracion\_prueba\_%`.* TO 'vecipaya_restauracion'@'%';``
  - V3: `CREATE ROLE vecipaya_restauracion LOGIN CREATEDB PASSWORD '…';` (restaura sin dueños ni permisos,
    así que no necesita ser miembro de ningún otro rol ni puede entrar a la base viva).
