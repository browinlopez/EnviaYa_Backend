# Migration Review — 2027_01_14_100000 y 100100 (la dirección principal)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Origen:** pedido del dueño (2026-12-29): guardar la casa de otra persona volvía residente a quien la guardaba —
  rama `feature/direccion-principal` → `main`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** una columna con valor de fábrica, un índice único parcial y relleno de datos
- **Status:** aplicada en local

## Alcance

- `100000`: `user_addresses.is_primary boolean NOT NULL DEFAULT false` y `ux_user_addresses_primary`
  (`user_id`, solo principales activas): máximo una por persona.
- `100100`: elige la principal de quien ya estaba registrado y cierra las residencias que no son de ella.

| Caso | Resultado |
|---|---|
| Residencia confirmada | Esa dirección es la principal y sigue confirmada; con varias, la última que se confirmó |
| Una sola dirección, o varias al mismo apartamento | Principal, con el estado que tenía |
| Varias y ninguna confirmada | Sin principal: se cierran las solicitudes y la app nueva le pregunta |

## Compatibilidad y datos

- **Código anterior:** compatible; no lee la columna.
- **App publicada:** la primera dirección queda como principal; editar (agregar y borrar) conserva la marca. Quien
  tenga varias sin confirmar solo puede escoger la suya con la app nueva.
- **Idempotencia:** no toca a quien ya tiene principal.
- **Bloqueos:** el índice se crea sin `CONCURRENTLY`: la tabla es pequeña.

## Verificación

- [x] Aplicada en `vecipaya_v3_visitas_test` y en tres copias.
- [x] `tests/V3/Conjuntos/DireccionPrincipalTest.php`: los cuatro casos, repetida sin cambios, y el índice.
- [ ] Sobre una copia de producción — no se corrió: no hay acceso.

## Despliegue y vuelta atrás

1. Se aplica con el despliegue de `main`. El registro dice cuántas eligió y cuántas residencias cerró.
2. `down()` quita la columna. Las residencias cerradas no se reabren solas.
