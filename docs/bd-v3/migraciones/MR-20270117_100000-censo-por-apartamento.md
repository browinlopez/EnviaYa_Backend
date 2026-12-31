# Migration Review — 2027_01_17_100000 (censo por apartamento)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Origen:** pedido del dueño (2026-12-30): propietario o arrendatario, vehículos y mascotas de cada apartamento —
  rama `feature/censo-e-informe` → `main`, después de `2027_01_16_100000`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** aditiva: cuatro tablas nuevas
- **Status:** aplicada en local

## Alcance

- `complex_censuses`: uno por apartamento, con quién lo llenó y si la administración ya lo revisó.
- `complex_vehicles`: la placa es única en el conjunto. `reviewed_at` va por vehículo: la portería solo reconoce los
  revisados, y cambiar una mascota no saca los que ya valían.
- `complex_pets`: tipo, nombre y raza.
- `complex_census_settings`: cuántos carros, motos y mascotas admite cada conjunto por apartamento (de fábrica, 10 de cada uno).
- **Nada se borra al mudarse:** el censo y sus renglones se desactivan con `ended_at` (`conjuntos:podar-casos`). Los índices
  únicos solo miran lo activo, así la placa queda libre para el siguiente apartamento.
- La app solo puede borrar en `complex_censuses`, y solo lo hace seis meses después de que la persona cierra su cuenta.

## Compatibilidad y datos

- **Código anterior:** compatible; no conoce las tablas. El módulo nace apagado.
- **Bloqueos:** ninguno sobre tablas con datos, salvo el breve de las llaves foráneas.

## Verificación

- [x] Aplicada en `vecipaya_v3_visitas_test`; ida y vuelta.
- [x] `tests/V3/Conjuntos/CensoTest.php`.
- [ ] Sobre una copia de producción — no se corrió: no hay acceso.

## Despliegue y vuelta atrás

`down()` borra las cuatro tablas con lo declarado: respaldar antes si ya hay datos.
