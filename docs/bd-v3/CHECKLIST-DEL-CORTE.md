# Checklist del corte: MySQL → V3

> **Estado (2026-12-24): el corte ya pasó; esto queda como registro.** La V3 entró en `main` el 2026-12-07
> (PR #147) y el PR #188 (2026-12-17) dice que producción ya corre sobre ella. Ese PR retiró
> `v3:migrar-datos`, las `DB_ORIGEN_*` y la conexión `mysql`: **la vuelta atrás de aquí ya no funciona**. Para
> restaurar se usa [`RESTAURAR-LA-BASE.md`](../RESTAURAR-LA-BASE.md).
>
> Las casillas sin marcar no tienen constancia en el repositorio: hay que comprobarlas en el servidor. Siguen
> importando el respaldo de la V3 probado, `ALERTAS_CORREO` y las claves de los roles. El dueño confirmó el 2026-12-24
> que los datos de la MySQL anterior ya están al día en la V3.

Lista para el día del corte real. El cómo de cada paso está en [MIGRACION-DE-DATOS](MIGRACION-DE-DATOS.md) y
las decisiones en [ADR-010](adr/ADR-010-migracion-de-datos.md). Los tiempos son los del ensayo general del
2026-12-03 con una copia fresca de producción (en local).

> La copia de MySQL tiene datos personales reales: no va al repositorio, a un log, a un chat ni a un ticket. Se
> carga en una base desechable y se borra al terminar.

## Quién hace qué

| Rol | Persona | Qué hace |
|---|---|---|
| **Dueño** | _(nombre)_ | Da el «adelante» al empezar y el «se queda» o «se vuelve» al final de la hora |
| **Operador** | _(nombre)_ | Dokploy, variables, copia, aprovisionamiento, migración y validación |
| **Humo** | _(nombre)_ | Prueba cada rol con cuentas reales (tienda, comprador, domiciliario, conjunto, panel) |
| **Soporte** | _(nombre)_ | Avisa a tiendas y conjuntos antes y después; anota a mano lo que se venda en la primera hora |

## Lo que mide el ensayo (2026-12-03)

| Fase | Tiempo |
|---|---|
| Cargar la copia (6,8 MB) en una MySQL desechable | 26 s |
| Aprovisionar la V3 nueva (`aprovisionar.sql` + migraciones + semilla) | 8–10 s |
| `v3:migrar-datos` (16 pasos; `pedidos` ≈ 46–50 s, `mostrador` ≈ 76–85 s) | 130–135 s |
| `v3:migrar-datos --validar` | 1 s |
| Segunda corrida (salta los 16 pasos) | 0 s |
| Humo automático de 4 roles (61 lecturas) | < 1 min |

Con margen para un servidor más lento y para lo humano: **ventana de 45 minutos** más la hora de decisión.

## Requisitos previos (días antes)

Ninguno se deja para el día del corte. Si uno no está, el corte se aplaza.

- [x] **La imagen corre sobre PostgreSQL** (resuelto en #65): `pdo_pgsql`, `pgsql` y el cliente 16
      (`pg_dump`, `psql`) del repositorio de PostgreSQL. Se quedan `pdo_mysql` (lo lee `v3:migrar-datos`) y
      el cliente de MySQL (la vuelta atrás vuelve a respaldar MySQL).
- [x] **El arranque no migra MySQL sobre la V3** (#65). Con `DB_CONNECTION=pgsql_v3` la API espera a
      PostgreSQL con el rol de runtime y migra **solo** `database/migrations_v3` con `pgsql_v3_migrador`, y
      solo si el contenedor tiene `DB_V3_MIGRATOR_PASSWORD`; sin ella no migra y lo dice en el log. La clave
      se borra del entorno antes de `config:cache` y de arrancar Octane. Reverb, worker y scheduler esperan
      a que `app.migrations` tenga la última migración V3 (en MySQL siguen esperando la tabla `cache`).
- [x] **Respaldo de la V3** (#65). Con `DB_CONNECTION=pgsql_v3`, `backup:run` usa la conexión
      `pgsql_v3_respaldo`: `pg_dump --schema=app --schema=audit` con el rol de solo lectura
      `vecipaya_respaldo`, que crea `aprovisionar.sql` si se le pasa `-v respaldo=… -v respaldo_clave=…`.
- [ ] **Probar `backup:run` contra la V3 del servidor de prueba** y restaurar esa copia en otro lado.
- [ ] **RPO ≤ 1 h y RTO ≤ 2 h** (decisión del dueño del 2026-12-05): en el servidor de prueba, `respaldos:horario`
      sube la copia horaria a `<APP_NAME>-horario/` (formato propio de `pg_dump`) y
      `respaldos:probar-restauracion` la restaura en una base desechable, la revisa, la borra y manda «bien» a
      `ALERTAS_CORREO`. El rol `vecipaya_restauracion` (`CREATEDB`, sin más) lo crea `aprovisionar.sql` con
      `-v restauracion=… -v restauracion_clave=…`; sus claves van en `RESTAURACION_DB_USERNAME`/`_PASSWORD`.
      Ensayar una vez [`docs/RESTAURAR-LA-BASE.md`](../RESTAURAR-LA-BASE.md) sección V3 y anotar cuánto tardó.
- [ ] **`ALERTAS_CORREO`** puesto y `php artisan alertas:revisar` en «bien» contra la V3 del servidor de prueba.
- [x] **El `down` sobrevive al redespliegue** (#65): `APP_MAINTENANCE_DRIVER=cache` con
      `APP_MAINTENANCE_STORE=mantenimiento` lo guarda en `storage/app/mantenimiento`, que es el volumen
      `storage_data`. Lo comparten los cuatro contenedores: en mantenimiento el worker tampoco procesa. `/up`
      responde 200 igual, así que el contenedor nuevo sale sano y el `--secret` sigue sirviendo.
- [ ] **PostgreSQL 16 en producción** como servicio de Dokploy, en la misma red, con volumen y respaldo propio.
- [ ] **Roles de la base**: `vecipaya_migrador` (dueño del esquema), `vecipaya_app` (runtime) y
      `vecipaya_respaldo` (solo lectura, para `pg_dump`), con claves nuevas y largas, guardadas en el gestor
      de claves. Las crea `aprovisionar.sql` con el superusuario, junto con `vecipaya_lector_auditoria`
      (sin login; deja al runtime leer la vista de auditoría del panel) antes de migrar.
- [ ] **Respaldo de MySQL verificado**: la copia de anoche restaurada en otro lado y contada.
- [ ] **ADR-010 aprobado** (lo está desde el 2026-12-03) y este checklist leído por los cuatro roles.
- [ ] **Versiones del panel, Aliados y la app** publicadas con lo que habla con la V3 (si alguna va detrás de
      una bandera, la bandera lista para encenderse en el paso 9). Las rutas `/v1` no cambian.
- [ ] **Bold**: `BOLD_IDENTITY_KEY`, `BOLD_SECRET_KEY`, `BOLD_ENTORNO=produccion`, `BOLD_BASE_URL`,
      `BOLD_TIMEOUT`, `BOLD_CONNECT_TIMEOUT` puestos y `BOLD_MODO_PRUEBAS` vacío; `php artisan bold:comprobar`
      en verde contra la V3 en un entorno de prueba.
- [ ] **Variables V3 preparadas en Dokploy** (sin aplicar): `DB_V3_HOST` (el nombre interno del servicio, nunca
      la IP pública), `DB_V3_PORT=5432`, `DB_V3_DATABASE`, `DB_V3_USERNAME`, `DB_V3_PASSWORD`, `DB_V3_SSLMODE`,
      `DB_V3_BACKUP_USERNAME`, `DB_V3_BACKUP_PASSWORD` y, opcional, `DB_V3_DUMP_BINARY_PATH` (vacío en la
      imagen). Ya desde antes del corte: `APP_MAINTENANCE_DRIVER=cache`, `APP_MAINTENANCE_STORE=mantenimiento`.
      `DB_V3_MIGRATOR_USERNAME`/`DB_V3_MIGRATOR_PASSWORD` en la API solo si se quiere que cada despliegue
      aplique las migraciones V3 nuevas; si no, solo en la sesión que migra. `DB_ORIGEN_*` **solo** ahí.
- [ ] **`APP_KEY` de producción** disponible en la sesión que migra: con otra clave ningún PIN de entrega abierto
      vale (ADR-010 §7). El ensayo usó una clave local, así que sus PIN no sirven de referencia.
- [ ] **Ensayo con la misma imagen** que irá a producción, en un servidor de prueba, de punta a punta.
- [ ] **Aviso a tiendas y conjuntos** con la hora de la ventana (de noche, fuera del horario de 7:00 a 22:00).

## El día del corte

T = hora de inicio de la ventana. Cada casilla se marca en voz alta en la llamada.

### T − 60 min: preparar

- [ ] Operador: el servidor con espacio, PostgreSQL arriba y vacío de bases V3 viejas.
- [ ] Operador: la sesión que migra tiene la `APP_KEY` de producción y las variables `DB_V3_*`, sin imprimirlas.
      Si es un `docker exec` en la API, con `-e APP_CONFIG_CACHE=/tmp/sin-cache.php`: la caché de configuración
      del contenedor no trae la clave del migrador ni las `DB_ORIGEN_*`.
- [ ] Soporte: segundo aviso a tiendas y conjuntos («en una hora, 45 minutos sin servicio»).
- [ ] Dueño: confirma que no hay pedidos pagados en línea esperando confirmación de Bold (panel → Pagos).

### T + 0: cerrar la puerta

- [ ] Operador: `php artisan down --secret=<al azar>` en la API (el webhook de Bold recibe 503 y reintenta).
- [ ] Operador: apagar en Dokploy el `scheduler` (resumen de las 7:00, copias, podas) y dejar que el `worker`
      vacíe la cola (`jobs` en 0); luego apagarlo. Reverb puede seguir.
- [ ] Operador: anotar los conteos rápidos de MySQL (pedidos, ventas de mostrador) para comparar.
- [ ] Operador: anotar el commit de la imagen MySQL que está en producción (es la vuelta atrás).

### T + 5: copia final

- [ ] `mysqldump --single-transaction --routines --triggers` de la base de producción.
- [ ] Cargar la copia en una MySQL desechable (otro puerto; nunca la de producción viva): ≈ 30 s.
- [ ] `DB_ORIGEN_*` apuntando a esa copia, solo en la sesión.

### T + 10: base V3 nueva

- [ ] `aprovisionar.sql` con el superusuario (`base`, `migrador`, `runtime`, `respaldo` y sus claves).
- [ ] `php artisan migrate --database=pgsql_v3_migrador --path=database/migrations_v3 --force`.
- [ ] `semilla_referencia.sql` con el migrador. (Las tres: ≈ 10 s.)

### T + 12: migrar

- [ ] `php artisan v3:migrar-datos` (≈ 2–3 min). Si un paso falla, se deshace solo: se lee el error, se corrige
      y se vuelve a correr; retoma en el paso que falló.
- [ ] Volver a correrlo: debe decir «ya estaba hecho» en los 16 pasos.

### T + 18: validar (puerta)

- [ ] `php artisan v3:migrar-datos --validar --informe=<fuera del repositorio>`.
- [ ] **Debe decir `Diferencias sin explicar: 0`.** Cualquier otra cifra para el corte: se vuelve atrás (abajo).
- [ ] Comparar con el ensayo: los conteos solo pueden crecer con lo vendido desde la copia del ensayo.
- [ ] Revisar `migracion.findings`: solo los hallazgos conocidos (forma de pago nula en fiados, intentos
      sintetizados, tablas que no se pasan).

### T + 20: cambiar la API

- [ ] En Dokploy: `DB_CONNECTION=pgsql_v3`, `AUDIT_TABLE=audit.audits` y las `DB_V3_*` del runtime. Las
      variables de MySQL se quedan (son la vuelta atrás).
- [ ] Redesplegar API, worker, scheduler y Reverb (el arranque rehace `config:cache`); el worker y el
      scheduler siguen apagados hasta el humo.
- [ ] El `down` sigue puesto tras redesplegar (vive en el volumen `storage_data`): comprobar que la API
      responde 503 y `/up` 200. Si Dokploy aún tiene `APP_MAINTENANCE_DRIVER=file`, `php artisan down --secret`
      otra vez apenas arranque la API.
- [ ] `php artisan bold:comprobar` en verde.
- [ ] `php artisan migrate:status --database=pgsql_v3_migrador --path=database/migrations_v3`: nada pendiente.

### T + 25: humo por rol

El panel entra con la URL del `--secret`; la app no puede saltarse el mantenimiento, así que su humo
(comprador y domiciliario) va en los primeros 5 minutos después de `up`, antes de avisar a nadie.


- [ ] **Tienda** (la de más pedidos): entrar; pedidos, historial, caja, catálogo, productos, fiado, efectivo,
      domiciliarios, ingresos, ventas de mostrador. Abrir caja y hacer una venta de mostrador de prueba que
      se anula enseguida.
- [ ] **Comprador** (el de más pedidos): entrar sin volver a escribir la clave (el token pasó); mis pedidos,
      direcciones, favoritos, fiado, avisos, tiendas cercanas.
- [ ] **Domiciliario**: pedidos, efectivo en mano igual al de MySQL, contrato, ingresos.
- [ ] **Administrador de conjunto**: resumen, residentes (los de siempre aparecen confirmados), celadores,
      turnos, portería, reportes.
- [ ] **Panel**: entrar de nuevo (las sesiones web no pasan); pedidos, pagos, liquidaciones, usuarios.
- [ ] Ninguna respuesta 500 en los logs de la API durante el humo.

### T + 35: abrir

- [ ] Encender worker y scheduler; `php artisan queue:restart`.
- [ ] `php artisan up`. Soporte avisa que el servicio volvió.
- [ ] Un pedido real pequeño de punta a punta (pago en línea con Bold incluido) en los primeros 15 minutos.

### T + 35 → T + 95: hora de decisión

- [ ] Operador vigila logs (500, colas, webhooks de Bold) y la latencia.
- [ ] Soporte anota a mano lo que se venda (pedido, tienda, valor): es lo que costaría volver atrás.
- [ ] **Al cumplirse la hora, el Dueño decide**: se queda o se vuelve. Después de esa hora no se vuelve.

## Vuelta atrás

**Antes de abrir** (validación con diferencias, humo con un 500 o Bold en rojo): `DB_CONNECTION=mysql`, quitar
`AUDIT_TABLE`, redesplegar **la imagen anterior** (el commit de `main` de antes del corte), encender worker y
scheduler, `php artisan up`. MySQL no se tocó: no se pierde nada.

> Solo cambiar `DB_CONNECTION=mysql` con la imagen de la V3 **no basta**: arranca (espera a MySQL, migra y
> respalda con `mysqldump`), pero sus modelos hablan el esquema V3 y las rutas responden 500 sobre MySQL
> (comprobado en local el 2026-12-03). Tener anotado el commit o la etiqueta de la imagen anterior en T − 60.

**Dentro de la hora de decisión**, si hay:

- un error que impide vender o cobrar y no tiene arreglo en minutos;
- dinero que no cuadra (cobros, efectivo del domiciliario, fiado) frente a lo anotado;
- webhooks de Bold que no confirman pedidos.

Se vuelve igual que arriba y se recargan a mano en MySQL las ventas anotadas en la hora (lo escrito en la V3 no
regresa solo). **Pasada la hora** no se vuelve: se corrige hacia adelante.

## Después

- [ ] Borrar la MySQL desechable y la copia de la sesión del operador.
- [ ] Dejar MySQL de producción en solo lectura una semana; luego archivarla.
- [ ] Primer respaldo nocturno de la V3 verificado (restaurado en otro lado) y la primera copia horaria
      probada con `php artisan respaldos:probar-restauracion`.
- [ ] Archivar y borrar el esquema `migracion` con otra migración.
- [ ] Quitar `DB_ORIGEN_*` de cualquier entorno, y `DB_V3_MIGRATOR_*` de todo lo que no sea la API.
