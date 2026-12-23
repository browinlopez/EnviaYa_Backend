<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Negocio\GastoDelNegocio;
use App\Queries\VentasDelNegocio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * «CUÁNTO TE QUEDA»: EL ESTADO DE PÉRDIDAS Y GANANCIAS, SIN CONTABILIDAD.
 *
 *     Lo que vendiste                         (productos − promociones)
 *   − Lo que te costaron esos productos       (costo × cantidad vendida)
 *   = Lo que le ganaste a los productos
 *   − Lo que cobra VeciPa'Ya                  (la comisión, `platform_fee`)
 *   − Los gastos del negocio                  (luz, agua, arriendo…)
 *   = Lo que te queda
 *
 * «Lo que vendiste» incluye el bono de bienvenida y los cupones que pone
 * VeciPa'Ya: se los repone a la tienda en el corte, así que no son pérdida.
 * `pagado_por_clientes` + `puso_vecipaya` = `ventas`.
 *
 * Se cuentan las VENTAS del periodo con la definición de `VentasDelNegocio`
 * (la misma de Pedidos, Ingresos y el Resumen económico): los pedidos
 * ENTREGADOS, por el día en que se pidieron, y las ventas del MOSTRADOR
 * cobradas. El domicilio no entra: es
 * del domiciliario. Las de mostrador no pagan comisión: no pasaron por la app.
 *
 * El costo de cada línea es el CONGELADO al vender (`unit_cost`); para las
 * ventas de antes de que existiera, el costo que tiene hoy el producto. Las
 * líneas sin ningún costo no se inventan: se cuentan aparte para decirle al
 * tendero cuáles le faltan, porque sin ellas la ganancia sale de más.
 */
class CuentaDelNegocio
{
    /**
     * @param  'mes'|'semana'  $periodo
     * @return array<string, mixed>
     */
    public function para(int $negocio, string $periodo, CarbonInterface $dia): array
    {
        $dia = CarbonImmutable::instance($dia);
        [$desde, $hasta] = $periodo === 'semana'
            ? [$dia->startOfWeek(), $dia->endOfWeek()]
            : [$dia->startOfMonth(), $dia->endOfMonth()];

        return $this->cuenta($negocio, $periodo, $desde, $hasta);
    }

    /**
     * La misma cuenta entre dos días cualesquiera (el calendario del panel:
     * hoy, esta semana, un rango a mano). Los gastos fijos cuentan por los
     * días del rango que caen en cada mes.
     *
     * @return array<string, mixed>
     */
    public function entre(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        return $this->cuenta(
            $negocio,
            'rango',
            CarbonImmutable::instance($desde)->startOfDay(),
            CarbonImmutable::instance($hasta)->endOfDay(),
        );
    }

    /** @return array<string, mixed> */
    private function cuenta(int $negocio, string $periodo, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {

        // Los pedidos vendidos con la definición de todo el panel
        // (`VentasDelNegocio`): entregados, con el pago confirmado, por el
        // día en que se pidieron.
        $pedidos = VentasDelNegocio::pedidosDeLaApp($negocio, $desde, $hasta)->withoutEagerLoads()->toBase()
            ->get(['sales.id as orderSales_id', DB::raw(VentasDelNegocio::IMPORTE_APP.' as importe')]);

        $ventasApp = (float) $pedidos->sum(fn ($o) => (float) $o->importe);
        $comision = VentasDelNegocio::comision($negocio, $desde, $hasta);

        [$costo, $sinCosto] = $this->costoDeLoVendido($negocio, $pedidos->pluck('orderSales_id')->all());

        [$ventasMostrador, $costoMostrador, $cuantasMostrador] = $this->mostrador($negocio, $desde, $hasta, $sinCosto);
        $ventas = $ventasApp + $ventasMostrador;
        $costo += $costoMostrador;
        /*
         * LOS GASTOS FIJOS, HASTA HOY. Las ventas solo existen hasta hoy; si los
         * gastos se cobraban por el periodo entero, un jueves temprano la semana
         * salía en pérdida aunque fuera buena. En un periodo ya cerrado no cambia
         * nada: el tope es su propio final.
         */
        $hoy = CarbonImmutable::now()->endOfDay();
        $hastaGastos = $hasta->gt($hoy) ? $hoy : $hasta;
        [$gastos, $detalle] = $hastaGastos->lt($desde)
            ? [0.0, []]
            : $this->gastos($negocio, $desde, $hastaGastos);

        $margen = $ventas - $costo;
        $queda = $margen - $comision - $gastos;
        $desglose = VentasDelNegocio::desglose($negocio, $desde, $hasta);

        return [
            'periodo' => $periodo,
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            // Hasta qué día se cuentan los gastos fijos (hoy, si el periodo sigue abierto).
            'gastos_hasta' => $hastaGastos->toDateString(),
            'pedidos' => $pedidos->count(),
            'ventas' => round($ventas, 2),
            // De dónde salió: la app y el mostrador.
            'ventas_app' => round($ventasApp, 2),
            'ventas_mostrador' => round($ventasMostrador, 2),
            'ventas_en_mostrador' => $cuantasMostrador,
            'costo_de_lo_vendido' => round($costo, 2),
            'margen' => round($margen, 2),
            'comision' => round($comision, 2),
            'gastos' => round($gastos, 2),
            'gastos_detalle' => $detalle,
            'queda' => round($queda, 2),
            'sin_costo' => $sinCosto,
            // Para el cierre de caja: lo vendido menos la comisión, sin productos ni gastos.
            'te_entra' => round($ventas - $comision, 2),
            // Lo que pagaron los clientes y lo que puso VeciPa'Ya (el bono se le paga a la tienda).
            'pagado_por_clientes' => $desglose['pagado_por_clientes'],
            'puso_vecipaya' => $desglose['puso_vecipaya'],
            'bono_bienvenida' => $desglose['bono_bienvenida'],
            'otros_de_vecipaya' => $desglose['otros_de_vecipaya'],
            'pedidos_con_bono' => $desglose['pedidos_con_bono'],
            // Lo que regaló la tienda con sus promociones: ya está restado de `ventas`.
            'promociones_tienda' => $desglose['promociones_tienda'],
            'formas_de_pago' => $desglose['formas_de_pago'],
        ];
    }

    /**
     * @param  list<int>  $pedidos
     * @return array{0: float, 1: array{lineas: int, ventas: float, productos: list<array{products_id: int, nombre: string}>}}
     */
    private function costoDeLoVendido(int $negocio, array $pedidos): array
    {
        if (! $pedidos) {
            return [0.0, ['lineas' => 0, 'ventas' => 0.0, 'productos' => []]];
        }

        // En la V3 la línea ya está en unidades del kardex: costo × cantidad, sin pasar por la libra.
        $lineas = DB::table('sale_items as d')
            ->leftJoin('business_products as pb', 'pb.id', '=', 'd.business_product_id')
            ->whereIn('d.sale_id', $pedidos)
            ->get([
                'd.product_id', 'd.quantity as amount', 'd.unit_cost', 'd.line_total',
                'pb.unit_cost as costo', 'd.product_name as name',
            ]);

        $costo = 0.0;
        $faltan = ['lineas' => 0, 'ventas' => 0.0, 'productos' => []];

        foreach ($lineas as $l) {
            // Lo que va al peso se cuenta por lo que se pesó (o lo pedido).
            $cantidad = (float) $l->amount;
            $unitario = $l->unit_cost ?? $l->costo;

            if ($unitario === null) {
                $faltan['lineas']++;
                $faltan['ventas'] += (float) $l->line_total;
                $faltan['productos'][$l->product_id] = [
                    'products_id' => (int) $l->product_id,
                    'nombre' => (string) $l->name,
                ];

                continue;
            }

            $costo += (float) $unitario * $cantidad;
        }

        $faltan['ventas'] = round($faltan['ventas'], 2);
        $faltan['productos'] = array_values($faltan['productos']);

        return [$costo, $faltan];
    }

    /**
     * Lo vendido en el mostrador: plata, costo y cuántas ventas. Las líneas
     * sin costo se suman a las que ya faltaban en los pedidos.
     *
     * @param  array{lineas: int, ventas: float, productos: list<array{products_id: int, nombre: string}>}  $sinCosto
     * @return array{0: float, 1: float, 2: int}
     */
    private function mostrador(int $negocio, CarbonImmutable $desde, CarbonImmutable $hasta, array &$sinCosto): array
    {
        $ventas = VentasDelNegocio::delMostrador($negocio, $desde, $hasta);

        $ids = (clone $ventas)->pluck('sales.id')->all();
        if (! $ids) {
            return [0.0, 0.0, 0];
        }

        $lineas = DB::table('sale_items as l')
            ->leftJoin('business_products as pb', 'pb.id', '=', 'l.business_product_id')
            ->whereIn('l.sale_id', $ids)
            ->get(['l.product_id as products_id', 'l.product_name as nombre', 'l.quantity as cantidad', 'l.unit_cost',
                'l.line_total', 'pb.unit_cost as costo']);

        $costo = 0.0;
        $yaListados = array_column($sinCosto['productos'], 'products_id');

        foreach ($lineas as $l) {
            $unitario = $l->unit_cost ?? $l->costo;

            if ($unitario === null) {
                $sinCosto['lineas']++;
                $sinCosto['ventas'] = round($sinCosto['ventas'] + (float) $l->line_total, 2);
                if (! in_array((int) $l->products_id, $yaListados, true)) {
                    $sinCosto['productos'][] = ['products_id' => (int) $l->products_id, 'nombre' => (string) $l->nombre];
                    $yaListados[] = (int) $l->products_id;
                }

                continue;
            }

            $costo += (float) $unitario * (float) $l->cantidad;
        }

        return [(float) $ventas->sum('sales.total'), $costo, count($ids)];
    }

    /**
     * Los gastos del periodo. Un fijo mensual cuenta entero en su mes; en una
     * semana, la parte de los días que caen en ella.
     *
     * @return array{0: float, 1: list<array{gasto_id: int, tipo: string, nombre: string, monto: float}>}
     */
    private function gastos(int $negocio, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $gastos = GastoDelNegocio::where('business_id', $negocio)->with('meses')->get();
        $detalle = [];
        $total = 0.0;

        foreach ($gastos as $g) {
            $monto = 0.0;

            if (! $g->esMensual()) {
                if ($g->starts_at->between($desde, $hasta)) {
                    $monto = (float) $g->amount;
                }
            } else {
                $mes = $desde->startOfMonth();
                while ($mes->lte($hasta)) {
                    $finDelMes = $mes->endOfMonth();
                    $activo = $g->starts_at->lte($finDelMes)
                        && ($g->ends_at === null || $g->ends_at->gte($mes));

                    if ($activo) {
                        $delMes = $g->meses->firstWhere('period', $mes->format('Y-m'));
                        $valor = (float) ($delMes->amount ?? $g->amount);
                        $ini = $desde->gt($mes) ? $desde : $mes;
                        $fin = $hasta->lt($finDelMes) ? $hasta : $finDelMes;
                        $dias = (int) round(abs($ini->startOfDay()->diffInDays($fin->startOfDay()))) + 1;
                        $monto += $valor * $dias / $mes->daysInMonth;
                    }

                    $mes = $mes->addMonth();
                }
            }

            if ($monto > 0) {
                $detalle[] = [
                    'gasto_id' => (int) $g->id,
                    'tipo' => $g->tipo,
                    'nombre' => (string) $g->name,
                    'monto' => round($monto, 2),
                ];
                $total += $monto;
            }
        }

        return [$total, $detalle];
    }
}
