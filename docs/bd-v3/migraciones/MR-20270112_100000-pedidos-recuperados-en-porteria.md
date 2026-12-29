# Migration Review — 2027_01_12_100000 y 100100 (los pedidos que la portería no anotó)

- **Project / version:** VeciPa'Ya V3 / PostgreSQL 16
- **Origen:** pedido del dueño (2026-12-28): el reporte del conjunto muestra pocas entradas y menos pedidos de los
  que hubo — rama `fix/pedidos-por-la-porteria` → `main`
- **Migration runner:** Laravel (`--database=pgsql_v3_migrador --path=database/migrations_v3`)
- **Change classification:** una columna nueva y relleno de datos
- **Status:** aplicada en local

## Alcance

- `100000`: `complex_entry_sales.recovered_at timestamptz NULL`. Nulo = lo anotó la portería.
- `100100`: une cada pedido entregado y sin entrada a la que su domiciliario tenía abierta en ese conjunto.

El hueco venía de `PorteriaController::verificar`: si el domiciliario volvía con pedidos nuevos y nadie le había
marcado la salida, respondía 409 `ya_adentro` y no anotaba nada.

Un pedido se une SOLO si coinciden el conjunto, el domiciliario y el día (Bogotá), la entrada es anterior a la
entrega y no tenía salida marcada (con 10 minutos de margen). No se crean entradas: lo demás queda sin unir y el
reporte lo dice en `libro.pedidos_sin_registro`.

## Compatibilidad y datos

- **Código anterior:** compatible; la columna es nula y nadie más la lee.
- **Idempotencia:** el pedido unido sale de la cuenta; correrla otra vez no une nada.
- **Limitación:** el conjunto sale de la dirección guardada del vecino, como en el resto de los reportes.
- **Si falla:** deja un aviso en el registro y no detiene el despliegue.

## Verificación

- [x] `migrate:rollback --step=2` y aplicada otra vez en `vecipaya_v3_visitas_test`.
- [x] `tests/V3/Conjuntos/PedidosPorLaPorteriaTest.php`: une el caso claro, es idempotente y no cruza conjunto,
      domiciliario, día ni entrada cerrada.
- [ ] Sobre una copia de producción — no se corrió: no hay acceso.

## Despliegue y vuelta atrás

1. Se aplica con el despliegue de `main`.
2. Después: `SELECT count(*) FROM app.complex_entry_sales WHERE recovered_at IS NOT NULL`.
3. `down()` borra solo las filas marcadas y quita la columna.
