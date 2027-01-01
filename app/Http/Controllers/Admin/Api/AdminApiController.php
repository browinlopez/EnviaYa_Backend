<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Order\OrdersSales;
use App\Queries\PedidosComoAntes;
use App\Queries\PedidosDelPanel;
use App\Queries\VentasDeMostrador;
use App\Services\Ajustes;
use App\Services\Negocios\HorarioDelNegocio;
use App\Services\ResumenDelPanel;
use App\Support\CifrasDeUnaVez;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class AdminApiController extends Controller
{
    public function overview(Request $request, ResumenDelPanel $resumen)
    {
        $dias = $resumen->rango($request);
        $desde = Carbon::now()->subDays($dias - 1)->startOfDay();
        $desdePrevio = (clone $desde)->subDays($dias);

        // Un solo recorrido de los pedidos para los dos periodos.
        $ordenes = PedidosComoAntes::tabla()
            ->where('o.sale_date', '>=', $desdePrevio)
            ->get(['o.orderSales_id', 'o.state', 'o.total', 'o.subtotal', 'o.domicilio', 'o.domiciliary_fee', 'o.sale_date']);

        $enPeriodo = fn ($o) => Carbon::parse($o->sale_date)->gte($desde);
        $entregadas = $ordenes->where('state', OrdersSales::ENTREGADO);

        $actual = $entregadas->filter($enPeriodo);
        $previo = $entregadas->reject($enPeriodo);

        $totales = [
            'revenue' => round($actual->sum('total'), 2),
            'revenue_prev' => round($previo->sum('total'), 2),
            'orders' => $ordenes->filter($enPeriodo)->count(),
            'orders_prev' => $ordenes->reject($enPeriodo)->count(),
            'avg_ticket' => $actual->count() ? round($actual->sum('total') / $actual->count(), 2) : 0,
            'delivery_fees' => round($actual->sum('domicilio'), 2),
            'courier_earnings' => round($actual->sum('domiciliary_fee'), 2),
        ];

        // El POS va aparte para no mezclarse con los ingresos de la app que mide el resto del tablero.
        $pos = VentasDeMostrador::resumen($desde, Carbon::now(), []);
        $posPrevio = VentasDeMostrador::resumen($desdePrevio, $desde, []);
        $totales['pos_revenue'] = $pos->revenue;
        $totales['pos_orders'] = $pos->orders;
        $totales['pos_revenue_prev'] = $posPrevio->revenue;

        /*
         * Conteos globales: no dependen del rango, describen el estado actual.
         *
         * Tres de estos los VUELVE A PEDIR un bloque de abajo con otro nombre
         * —`businesses_total`, `products_total`, `unpaid_orders`—, así que los
         * cuenta `ResumenDelPanel` y los dos lados leen el mismo número. La
         * respuesta no cambia: eran la misma cifra con dos etiquetas, y la
         * sonda de consultas las veía salir dos veces cada una.
         */
        [$abierto, $ataduras] = HorarioDelNegocio::sqlDeAbierto();

        // Los ocho conteos del tablero viajan juntos en una sola ida a la base.
        $c = $resumen->totalesDelTablero([
            'users' => CifrasDeUnaVez::contar(DB::table('users')),
            'active_orders' => CifrasDeUnaVez::contar(PedidosComoAntes::tabla()->whereIn('o.state', OrdersSales::ACTIVOS)),
            // Pedidos que llevan más de un día sin llegar a entregado: la
            // señal más barata de que algo se atascó.
            'stalled_orders' => CifrasDeUnaVez::contar(PedidosComoAntes::tabla()
                ->whereIn('o.state', OrdersSales::ACTIVOS)
                ->where('o.sale_date', '<', Carbon::now()->subDay())),
            // Aceptados, para llevar y sin nadie asignado pasado el tiempo fijado en Ajustes.
            'waiting_courier' => CifrasDeUnaVez::contar(DB::table('sales as s')
                ->where('s.channel', '<>', 'pos')
                ->where('s.fulfillment_type', 'delivery')
                ->where('s.status', 'confirmed')
                ->whereNotNull('s.accepted_at')
                ->where('s.accepted_at', '<', Carbon::now()->subMinutes((int) Ajustes::valor('operacion.minutos_sin_domiciliario')))
                ->whereNotExists(fn ($q) => $q->from('delivery_assignments as a')
                    ->whereColumn('a.sale_id', 's.id')->whereNull('a.ended_at'))),
            // En pausa a mano justo cuando su horario dice que debería estar recibiendo pedidos.
            'paused_in_hours' => CifrasDeUnaVez::contar(DB::table('businesses')
                ->where('is_active', true)
                ->where('approval_status', 'aprobado')
                ->where('is_accepting_orders', false)
                ->whereRaw($abierto, $ataduras)),
        ]);

        $totales += [
            'users' => $c['users'],
            'businesses' => $c['business'],
            'products' => $c['products'],
            'active_orders' => $c['active_orders'],
            'pending_payment' => $c['sin_pago'],
            'stalled_orders' => $c['stalled_orders'],
            'waiting_courier' => $c['waiting_courier'],
            'paused_in_hours' => $c['paused_in_hours'],
        ];

        $panel = new PedidosDelPanel;
        $repartidores = $panel->resumenDomiciliarios();
        $totales['couriers_total'] = $repartidores->count();
        $totales['couriers_available'] = $repartidores->where('available', 1)->count();
        $topeSimultaneo = (int) Ajustes::valor('operacion.entregas_simultaneas');
        $totales['couriers_at_limit'] = $topeSimultaneo > 0
            ? $repartidores->where('active_deliveries', '>=', $topeSimultaneo)->count()
            : 0;

        // Nombres, teléfonos y ganancias solo a quien tiene el módulo que los muestra.
        $veClientes = $resumen->veAlguno($request, 'usuarios');
        $veFlota = $resumen->veAlguno($request, 'domiciliarios');
        $veGanancias = $resumen->veAlguno($request, 'pagos', 'liquidaciones', 'reportes.financiero');

        if (! $veGanancias) {
            unset($totales['courier_earnings']);
        }

        $sinGanancias = fn ($d) => $veGanancias ? $d : (object) Arr::except((array) $d, ['earnings']);

        $recientes = $panel->ordenesBase()->orderByDesc('o.sale_date')->limit(10)->get()
            ->map(function ($o) use ($veClientes, $veFlota, $veGanancias) {
                $fuera = array_merge(
                    $veClientes ? [] : ['buyer_name', 'buyer_phone', 'address'],
                    $veFlota ? [] : ['domiciliary_name'],
                    $veGanancias ? [] : ['domiciliary_fee'],
                );

                return (object) Arr::except((array) $o, $fuera);
            });

        return response()->json([
            'range' => $dias,
            'totals' => $totales,
            'series' => $resumen->serieDiaria($entregadas, $desde, $dias),
            'orders_by_state' => PedidosComoAntes::tabla()
                ->selectRaw('o.state, COUNT(*) as count')
                ->groupBy('o.state')
                ->orderBy('o.state')
                ->get(),
            'top_businesses' => $resumen->topNegocios($desde),
            'couriers' => $veFlota ? $repartidores->sortByDesc('deliveries')->map($sinGanancias)->values() : [],
            'recent_orders' => $recientes,
        ] + $resumen->bloquesDelInicio($request));
    }
}
