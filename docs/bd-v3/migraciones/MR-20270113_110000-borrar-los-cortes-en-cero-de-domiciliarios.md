# Migration Review — 2027_01_13_110000 (borrar los cortes en cero de domiciliarios)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Origen:** pedido del dueño (2026-12-30): al domiciliario solo se le pagan bonificaciones y esos borradores
  salían solos cada madrugada — rama `fix/sin-corte-automatico-de-domiciliarios` → `main`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** borrado de datos; no cambia el esquema
- **Status:** probada en local

## Alcance

Borra un corte SOLO si es de domiciliario, está en borrador, lo creó el sistema (`created_by` nulo), suma $0, no
cobró efectivo ni arrastró saldo, y no tiene giros, ajustes, entregas de efectivo, asientos, devoluciones ni otro
corte que parta de él. Los de tiendas no se tocan. Los pedidos quedan libres para un corte a mano.

El candado `trg_settlements_approval` prohíbe borrar cortes: se quita y se repone dentro de la misma transacción.

## Compatibilidad y datos

- **Efectivo del domiciliario:** no cambia; sale del libro de movimientos.
- **Idempotencia:** la segunda corrida no encuentra nada.
- **Rastro:** los ids borrados quedan en el registro del servidor.

## Verificación

- [x] Con el usuario migrador en `vecipaya_v3_visitas_test`: borra los dos en cero y deja el que tiene plata, el
      hecho a mano, el que lleva ajuste y el de la tienda. El candado queda puesto.
- [ ] Sobre una copia de producción — no se corrió: no hay acceso.

## Vuelta atrás

`down()` no hace nada: eran borradores en cero. Se pueden volver a generar a mano desde el panel.
