# Migración de datos: MySQL → V3

> **Estado (2026-12-24): registro histórico.** El comando `v3:migrar-datos` y las `DB_ORIGEN_*` se retiraron en
> el PR #188: lo de abajo ya no se puede correr con el código de hoy.
>
> **Datos al día.** El dueño confirmó el 2026-12-24 que la V3 ya tiene los datos al día. El PR #147 contaba
> que la primera carga trajo solo una parte (una tienda real, un conjunto y las cuentas de prueba).

Cómo pasar los datos de producción (MySQL) a una base V3 nueva en PostgreSQL. Las decisiones que el dueño debe
aprobar están en [ADR-010](adr/ADR-010-migracion-de-datos.md); el mapeo tabla a tabla, en
[MAPEO-V2-V3](MAPEO-V2-V3.md).

> La copia de MySQL tiene datos personales reales: nunca va al repositorio, a una prueba, a un log ni a un
> ticket. Se carga en una base desechable y se borra al terminar.

## Cómo correrla (local)

1. Una MySQL desechable con la copia (otro puerto, nunca la MySQL de trabajo):

   ```bash
   docker run -d --name vecipaya-mysql-etl -e MYSQL_ROOT_PASSWORD=<al azar> -e MYSQL_DATABASE=produccion \
     -p 127.0.0.1:3307:3306 mysql:8.0 --character-set-server=utf8mb4
   docker exec -i vecipaya-mysql-etl mysql -uroot -p<clave> produccion < copia.sql
   ```

2. Una base V3 **nueva** (nunca `vecipaya_v3` ni `vecipaya_v3_test`): `aprovisionar.sql` con `base=vecipaya_v3_etl`,
   las migraciones V3 con `DB_V3_DATABASE=vecipaya_v3_etl` y `semilla_referencia.sql` (lo mismo que hace
   `scripts/v3-local.ps1`).
3. Las variables `DB_ORIGEN_*` (ver `.env.example`) **solo en la sesión**, y:

   ```bash
   DB_V3_DATABASE=vecipaya_v3_etl php artisan v3:migrar-datos            # migra (≈ 2 min con la copia actual)
   DB_V3_DATABASE=vecipaya_v3_etl php artisan v3:migrar-datos --validar --informe=/ruta/fuera/del/repo.txt
   ```

   `--solo=pedidos` corre un paso. El comando escribe con `pgsql_v3_migrador` (el dueño del esquema), se niega a
   escribir en una base `*_test` o en una con usuarios que no empezó él, y lee las horas de MySQL como hora de
   pared de Bogotá (`--zona`; VERIFIED: los `timestamp` leídos en UTC dan las 7:00–22:00 de las tiendas).

## Orden de los pasos

| # | Paso | Qué hace |
|---|---|---|
| 1 | `tablas_sin_migrar` | Para si una tabla que no se pasa trae filas; anota lo que no se pasa a propósito |
| 2 | `reserva_de_ids` | Sube cada secuencia por encima del mayor id de MySQL |
| 3 | `catalogos` | Comprueba la semilla id por id; pasa áreas, permisos de área y categorías |
| 4 | `identidad` | Usuarios, roles de plataforma, archivos, compradores, dueños, tokens vigentes, dispositivos |
| 5 | `negocios` | Organizaciones, negocios, dueños y su membresía, domiciliarios, conjuntos, direcciones y residencia |
| 6 | `catalogo` | Grupos, productos, alias, cargas, ofertas (libra en gramos) y lote `unico` |
| 7 | `apertura` | Saldo inicial del kardex (ADR-010 §4) |
| 8 | `preparacion` | Anunciantes; promociones, cupones, cupos de fiado y vínculos abiertos para la carga (ADR-010 §2) |
| 9 | `pedidos` | Cada pedido recorre su ciclo: líneas, dirección, entrega, descuentos (cupón y promoción aparte), pago, reserva, asignación, entrega o cancelación |
| 10 | `mostrador` | Por día y tienda: turno, ventas, inventario sin reserva, promoción (`descuento` y `ventas_mostrador_promociones` → `sales.discount` y `sale_discounts`, la paga la tienda; una copia sin esas columnas pasa sin descuento), pago, caja y cierre sin arqueo |
| 11 | `fiado` | Abonos en orden y cupo real |
| 12 | `cortes` | Corte en borrador con renglones (y QR), aprobado y giro si estaba pagado |
| 13 | `logistica` | GPS, reseñas, incidentes, depósitos y sus apuntes |
| 14 | `comunicacion` | Chats, preórdenes, avisos, PQRS, fallos de la app, portería |
| 15 | `finanzas` | Gastos, comprobantes, ajustes, auditoría |
| 16 | `cierre` | Repone lo abierto en `preparacion` y deja cada secuencia en `max(id)` |

## Idempotencia

- Cada paso corre en **una transacción**: o queda entero y anotado en `migracion.steps`, o no deja nada.
- Volver a correr el comando salta los pasos terminados y retoma el que falló (VERIFIED: la segunda corrida
  salta los 16). Para empezar de cero se recrea la base V3.
- Con ~40.000 filas un paso es un lote; si el volumen crece, `pedidos` y `mostrador` se parten por rango de id
  con la misma idea (la transacción por lote y la marca en `migracion.steps`).

## Lo que no se pasa y por qué

| Qué | Por qué |
|---|---|
| PIN de entrega en claro | La V3 lo deriva del id con la `APP_KEY` (ADR-005 §3) |
| Sesiones web, caché, colas, `failed_jobs`, `migrations` | Se reconstruyen; la cola se drena antes del corte |
| Tokens de la app vencidos, enlaces de cambio de clave | Ya no sirven (los vigentes sí pasan) |
| Spatie (`permissions`, `model_has_*`, `role_has_permissions`) y `rol` | Sin uso (ADR-002); los roles son la semilla `roles` |
| `status_history` | El historial lo escribe el trigger; el motivo pasa a `sales.cancellation_reason` |
| GPS y avisos leídos de más de 90 días; datos de visitantes de más de un año | Retención de ADR-007 y ADR-008 |
| Campañas, banners, compras, devoluciones, `business_hours` y demás tablas vacías | Vacías el 2026-12-01; si traen filas el paso 1 para |

## Validación (`--validar`)

Solo conteos, sumas e ids técnicos (sin datos de personas), en consola y en el archivo de `--informe` (que el
comando rechaza dentro del repositorio):

- filas por entidad, MySQL contra V3 (con la retención descontada);
- pedidos por estado 1–6 calculado (`OrdersSales::ESTADO_SQL`) y su total;
- descuentos: el total (pedidos y mostrador) y lo que paga cada uno (tienda, plataforma, anunciante; ADR-009 hecho 40);
- dinero: total por negocio × mes × canal, cobrado, comisiones, devoluciones, saldos del fiado por cuenta,
  efectivo por domiciliario, cortes y giros, comprobantes, gastos;
- inventario: vendible por oferta contra `amount`/`stock_weight` (sin las de lote vencido, que la V3 no vende);
- usuarios por rol de MySQL contra el rol calculado;
- saldos derivados recalculados (físico = Σ movimientos, apartado = Σ reservas, ventas descontadas) y que no
  quede abierto nada de `preparacion`;
- los hallazgos del origen (`migracion.findings`) y qué se hizo con cada uno.

Resultado en `vecipaya_v3_etl`: **0 diferencias sin explicar** con la copia del 2026-12-01 y con la del
2026-12-03 (ensayo general: 130–135 s la migración, 1 s la validación). Repetido el 2026-12-04 con los
descuentos por origen: 0 diferencias, 76 descuentos (todos promociones de la tienda), 106 s.

## El corte real

El paso a paso con tiempos, responsables y requisitos está en [CHECKLIST-DEL-CORTE](CHECKLIST-DEL-CORTE.md).

1. **Antes:** ADR-010 aprobado; ensayo general con una copia fresca, midiendo el tiempo; `APP_KEY` de producción
   en el entorno que corre la migración; respaldo de MySQL verificado (restaurado en otro lado).
2. **Ventana** (≈ 45 min con el volumen de hoy; la migración tarda ~2,5 min): modo mantenimiento en la API,
   panel y tareas programadas apagadas, colas drenadas; `mysqldump --single-transaction` final.
3. Base V3 nueva aprovisionada y migrada → `v3:migrar-datos` → `--validar` (debe dar 0 diferencias).
4. Cambiar la API a `DB_CONNECTION=pgsql_v3`, `AUDIT_TABLE=audit.audits`; humo con una tienda y un comprador
   reales; quitar el mantenimiento.
5. **Vuelta atrás:** MySQL no se toca durante la ventana; si algo falla antes de abrir, se vuelve a
   `DB_CONNECTION=mysql`. Después de abrir, lo escrito en la V3 no regresa solo a MySQL: la decisión de volver
   atrás se toma en la primera hora y cuesta lo vendido en ese rato (anotarlo a mano).
6. Después: archivar y borrar el esquema `migracion` con otra migración; borrar la copia de MySQL.
