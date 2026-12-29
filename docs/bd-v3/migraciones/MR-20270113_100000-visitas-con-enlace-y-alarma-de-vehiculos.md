# Migration Review — 2027_01_13_100000 (visitas con enlace y alarma de vehículos)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Origen:** pedido del dueño (2026-12-28) — rama `feature/visitas-con-enlace` → `main`
- **Change classification:** aditiva (dos tablas, dos columnas nulas, índices)
- **Status:** aplicada en local

## Alcance

- `complex_visit_invitations`: conjunto, apartamento, residente, motivo, día y anulación. El código se busca por su
  SHA-256; cifrado se guarda solo para que el residente pueda volver a compartir el enlace.
- `complex_visit_registrations`: lo que llenó el visitante, con la versión de la política y la hora en que aceptó.
  `UNIQUE (invitation_id, document)`: repetir la cédula corrige.
- `complex_entries.visit_registration_id` (SET NULL) y `complex_entries.vehicle_alerted_at` (un solo aviso).

## Datos personales

- Quien se registró y nunca entró se anonimiza a los 30 días; quien entró, al año (`visitantes:anonimizar`).
- Se borran nombre, cédula, teléfono y placa; la fila queda para que las cantidades no cambien.
- La baja de la cuenta anula los enlaces vigentes del residente.

## Compatibilidad y riesgo

- El código anterior no lee nada de esto. `ALTER TABLE ... ADD COLUMN` nula no reescribe la tabla.
- Los índices sobre `complex_entries` son parciales y la tabla es pequeña.
- La primera corrida de `porteria:vehiculos-sin-salir` puede avisar de vehículos de los dos últimos días sin salida.

## Verificación

- [x] Aplicada, `migrate:rollback --step=1` y aplicada otra vez.
- [x] `VisitasConEnlaceTest` y `AlarmaDeVehiculosTest`.

## Vuelta atrás

`down()` quita columnas y tablas. Se pierden las invitaciones; las entradas de la portería quedan intactas.
