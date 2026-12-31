# Migration Review — 2027_01_16_100000 (PQRS y mudanzas del conjunto)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Origen:** pedido del dueño (2026-12-30): el vecino le escribe a su administración y aparta turno para el trasteo —
  rama `feature/pqrs-y-mudanzas` → `main`, después de `2027_01_15_100000`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** aditiva: cuatro tablas nuevas
- **Status:** aplicada en local

## Alcance

- `complex_cases` y `complex_case_messages`: el caso, su conversación y su estado. Van aparte de `support_requests`
  para que el equipo de VeciPa'Ya no reciba los reclamos internos de un edificio, ni al revés.
- `ck_complex_cases_answered`: un caso no puede quedar resuelto ni cerrado sin respuesta.
- `complex_moves`: turnos de mudanza. `ux_complex_moves_turno` impide dos confirmadas en el mismo turno; el cruce con
  turnos de otra duración lo revisa el servicio con la fila de `complex_move_settings` bloqueada.
- `complex_move_settings`: días, horario, duración y si se aprueban. Se crea sola la primera vez que se usa.
- La app solo puede borrar en `complex_cases` (casos cerrados hace más de dos años); los mensajes caen en cascada.
- Las fotos van en `media_files` (`complex_case` y `support_request`), sin tabla nueva.

## Compatibilidad y datos

- **Código anterior:** compatible; no conoce las tablas. Los módulos nuevos nacen apagados.
- **Bloqueos:** ninguno sobre tablas con datos, salvo el breve de las llaves foráneas.

## Verificación

- [x] Aplicada en `vecipaya_v3_visitas_test`; ida y vuelta.
- [x] `tests/V3/Conjuntos/PqrsDelConjuntoTest.php` y `tests/V3/Conjuntos/MudanzasTest.php`.
- [ ] Sobre una copia de producción — no se corrió: no hay acceso.

## Despliegue y vuelta atrás

`down()` borra las cuatro tablas con sus casos y turnos: respaldar antes si ya hay datos.
