# Migration Review — 2027_01_15_100000 (mi conjunto en la app)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Origen:** pedido del dueño (2026-12-29): el vecino consulta paquetes y comunicados, y pide zonas comunes —
  rama `feature/mi-conjunto` → `main`, después de `2027_01_14_100100`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** aditiva: una tabla, cuatro columnas y un CHECK más amplio
- **Status:** aplicada en local

## Alcance

- `complex_modules`: módulo prendido o apagado por conjunto. **Sin fila vale lo de fábrica** (paquetes, cartelera y
  zonas, prendidos), así que ningún conjunto pierde lo que ya usa.
- `complex_areas.requires_approval`, `true` de fábrica: nadie recibe reservas confirmadas solas sin haberlo escogido.
- `complex_area_bookings`: estados `pendiente` y `rechazada`, y quién decidió, cuándo y por qué.
- El trigger `guard_area_booking` no cambia: ya revisa el cruce al pasar a `confirmada`, también al aprobar.

## Compatibilidad y datos

- **Código anterior:** compatible; solo escribe `confirmada` y `cancelada`.
- **Bloqueos:** las tablas son pequeñas; el CHECK se valida en el momento.

## Verificación

- [x] Aplicada en `vecipaya_v3_visitas_test`; ida y vuelta.
- [x] `tests/V3/Conjuntos/MiConjuntoDelVecinoTest.php`.
- [ ] Sobre una copia de producción — no se corrió: no hay acceso.

## Despliegue y vuelta atrás

`down()` pasa a `cancelada` lo pendiente y lo rechazado, y borra los interruptores.
