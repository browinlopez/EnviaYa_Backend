# MR 2027-01-22 10:00 — Asambleas del conjunto

**Migración:** `2027_01_22_100000_asambleas_del_conjunto.php` · aditiva.

- `complex_assembly_settings`: quórum, poderes por persona, días de citación y si vota quien está en mora.
- `complex_unit_coefficients`: el coeficiente de cada apartamento, en porcentaje.
- `complex_coefficient_uploads`: qué pasó con cada Excel de coeficientes. El archivo no se guarda.
- `complex_assemblies`: la citación y su estado. No se borra: se cancela con motivo.
- `complex_assembly_units`: asistencia y coeficiente de cada apartamento, copiado al empezar.
- `complex_assembly_proxies`: poderes. La cédula del apoderado se borra un año después de la asamblea.
- `complex_assembly_questions`: votaciones. Solo una abierta a la vez. El resultado queda fijo al cerrarla.
- `complex_assembly_votes`: quién votó. En una votación secreta la base **impide** guardar qué votó.
- `complex_assembly_tallies`: la suma de cada opción, sin apartamento ni fecha.

**Volver atrás:** `down()` quita las tablas. Se pierden asambleas y coeficientes: sacar copia antes.
