# Migration Review — 2027_01_18_100000 (convivencia y cartera)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Origen:** pedido del dueño (2026-12-30): llamados de convivencia y estado de cuenta de la administración, solo consulta —
  rama `feature/convivencia-y-cartera` → `main`, después de `2027_01_17_100000`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** aditiva: seis tablas nuevas y una columna en `complex_censuses`
- **Status:** aplicada en local

## Alcance

- `complex_incidents` y `complex_incident_messages`: el hecho, la respuesta del apartamento y cómo terminó. No hay multas ni
  montos. Cerrar o anular exige decir por qué (`ck_complex_incidents_closed`).
- `complex_balance_sheets`: un corte por fila, con su fecha y si vino de Excel o a mano. Solo uno vigente por conjunto
  (`ux_complex_balance_sheets_vigente`); los demás son el histórico.
- `complex_balances`: lo que debe cada apartamento por concepto y mes en ese corte. Quitar un renglón lo desactiva (`ended_at`).
- `complex_balance_uploads`: qué pasó con cada Excel. El archivo se borra al terminar; quedan las filas malas de la última carga.
- `complex_balance_settings`: si los arrendatarios la ven.
- `complex_censuses.owner_verified_at`: desde cuándo la administración da por cierto que ese apartamento es de su propietario.
- La app puede borrar en `complex_incidents` (a los dos años de cerrados). En la cartera no borra nada.

## Compatibilidad y datos

- **Código anterior:** compatible; no conoce las tablas ni la columna. Los dos módulos nacen apagados y el servidor no deja
  prenderlos hasta la revisión del abogado (`ModulosDelConjunto::CATALOGO`, `en_revision`). Revisados y liberados el 2026-12-31: nacen apagados, por conjunto.
- **Bloqueos:** el `ALTER` agrega una columna sin valor por defecto: breve.
- **Datos:** marca `owner_verified_at` en los censos ya revisados de propietarios.

## Verificación

- [x] Aplicada en `vecipaya_v3_visitas_test`; ida y vuelta.
- [x] `tests/V3/Conjuntos/ConvivenciaTest.php` y `tests/V3/Conjuntos/CarteraTest.php`.
- [ ] Sobre una copia de producción — no se corrió: no hay acceso.

## Despliegue y vuelta atrás

`down()` borra las seis tablas y la columna: respaldar antes si ya hay llamados o cartera.
