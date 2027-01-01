<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\HistorialDePedidosRequest;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Queries\CifrasDeLaTienda;
use App\Queries\DevueltoPorVenta;
use App\Queries\PlataDelDia;
use App\Queries\VentasDelNegocio;
use App\Services\CreditoDeTienda;
use App\Services\Devoluciones\CuentaDeLaDevolucion;
use App\Services\Devoluciones\MismoDia;
use App\Services\Devoluciones\SaldoAFavor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * EL ARCHIVO DE PEDIDOS DE LA TIENDA.
 *
 * El tablero es lo de AHORA: lo que hay que aceptar, preparar y despachar,
 * más lo que se cerró hoy. Todo lo anterior vivía en la misma respuesta —el
 * endpoint del tablero devolvía cada pedido desde que la tienda abrió— y eso
 * tiene dos problemas: la respuesta crece sin tope, y la columna «Entregados»
 * acababa enseñando entregas de hace meses.
 *
 * Acá vive el resto, con su rango de fechas. Es la pantalla a la que alguien
 * entra con una pregunta concreta: «¿y el pedido de la señora del martes?»,
 * «¿cuánto vendí la semana pasada?», «¿cuántos me cancelaron?».
 *
 * SOLO PEDIDOS CERRADOS. Los abiertos no son historia: están en el tablero y
 * sacarlos de ahí sería esconderlos. Si alguien pide el rango de hoy, lo que
 * ve son los cerrados de hoy, los mismos de la cuarta columna.
 *
 * EL RANGO SE ACOTA A 92 DÍAS. Sin tope, una fecha de hace cinco años hace
 * que el servidor recorra la tabla entera para pintar una pantalla que nadie
 * va a leer entera. Tres meses cubren «la semana pasada», «el mes pasado» y
 * el trimestre, que es lo que de verdad se consulta.
 */
class HistorialDePedidosController extends Controller
{
    /*
     * LOS ESTADOS VIENEN DE `OrdersSales`, no de una copia privada.
     * Estaban declarados aqui y en otras ocho clases: la misma decision
     * tomada nueve veces. Ver la cabecera de esas constantes en el modelo.
     */

    private const DIAS_MAXIMOS = 92;

    /**
     * Cuantos por pagina cuando nadie lo pide.
     *
     * Lo que cabe de un vistazo en una pantalla de ordenador. El telefono
     * pide menos --la lista se trae sola segun se baja-- y lo dice con
     * `por_pagina`.
     */
    private const POR_PAGINA = 25;

    public function index(HistorialDePedidosRequest $request)
    {
        $businessId = (int) $request->attributes->get('busines_id');

        $datos = $request->validated();

        [$desde, $hasta] = $this->ventana($datos);

        $base = fn () => OrdersSales::where('sales.business_id', $businessId)
            ->confirmados()
            ->whereIn('sales.status', ['completed', 'cancelled'])
            // El mismo día que la plata y el Cierre: el programado sale el día para el que se programó.
            ->whereRaw('('.VentasDelNegocio::DIA_DE_LA_PLATA_SQL.') BETWEEN ? AND ?', [$desde, $hasta]);

        $consulta = $base();

        if (($datos['estado'] ?? 'todos') === 'entregados') {
            $consulta->where('sales.status', 'completed');
        } elseif (($datos['estado'] ?? 'todos') === 'cancelados') {
            $consulta->where('sales.status', 'cancelled');
        }

        /*
         * Tres bolsillos, no los siete métodos de la tabla: efectivo, el
         * crédito de la tienda y todo lo demás —tarjetas, QR,
         * transferencias—, que para el tendero es la misma plata. Es el mismo
         * criterio que usa la pantalla de Ingresos.
         */
        $pago = $datos['pago'] ?? 'todos';

        // El medio vive en `payments` (ADR-005): se filtra por la forma de pago real de la venta.
        $medio = '(SELECT p.payment_method_id FROM payments p WHERE p.id = '.Payment::vigenteSql('sales.id').')';

        if ($pago === 'efectivo') {
            $consulta->whereRaw("{$medio} = 1");
        } elseif ($pago === 'fiado') {
            $consulta->whereRaw("{$medio} = ?", [CreditoDeTienda::METODO]);
        } elseif ($pago === 'app') {
            $consulta->whereRaw("{$medio} NOT IN (1, ?, ?)", [CreditoDeTienda::METODO, SaldoAFavor::METODO]);
        } elseif ($pago === 'saldo') {
            $consulta->whereRaw("{$medio} = ?", [SaldoAFavor::METODO]);
        }

        if ($request->boolean('con_devolucion')) {
            $consulta->whereExists(fn ($q) => $q->from('returns as r')->whereColumn('r.sale_id', 'sales.id')
                ->whereIn('r.status', CuentaDeLaDevolucion::HECHAS)->selectRaw('1'));
        }

        $pagina = $consulta
            ->with(['buyer.user:id,name', 'domiciliary.user:id,name'])
            ->orderByDesc('sales.created_at')
            ->paginate($datos['por_pagina'] ?? self::POR_PAGINA, ['*'], 'pagina', $datos['pagina'] ?? 1);

        // Lo devuelto de la página en una sola consulta, y el cierre de hoy una vez para todos.
        $devuelto = DevueltoPorVenta::de(collect($pagina->items())->map(fn ($p) => (int) $p->id)->all());
        $mismoDia = app(MismoDia::class);
        $cierreDeHoy = $mismoDia->ultimoCierre($businessId);
        $dias = $mismoDia->diasDeLaPlata(collect($pagina->items())->map(fn ($p) => (int) $p->id)->all());

        $pedidos = $pagina
            /*
             * Sólo lo que la tabla enseña. Con los modelos completos salían el
             * correo del comprador y del domiciliario, su rol y su estado, y
             * columnas internas del pedido (comisiones, la ruta trazada…).
             * La forma anidada —`buyer.user.name`— se conserva para que la
             * pantalla no cambie.
             */
            ->through(fn ($p) => [
                'orderSales_id' => $p->orderSales_id,
                'sale_date' => $p->sale_date,
                'delivery_date' => $p->delivery_date,
                'total' => (float) $p->total,
                'methods_id' => (int) $p->methods_id,
                'state' => (int) $p->state,
                'buyer' => ['user' => ['name' => $p->buyer?->user?->name]],
                'domiciliary' => ['user' => ['name' => $p->domiciliary?->user?->name]],
                'pedido_de_empleado' => (bool) $p->is_employee_purchase,
                // El total solo cambia si salió plata; lo que quedó a saldo a favor se dice aparte.
                'devuelto_plata' => $devuelto[(int) $p->id]['plata'] ?? 0.0,
                'devuelto_saldo' => $devuelto[(int) $p->id]['saldo'] ?? 0.0,
                'total_despues' => round(max(0.0, (float) $p->total - ($devuelto[(int) $p->id]['plata'] ?? 0.0)), 2),
                'se_puede_devolver' => $p->status === 'completed'
                    && $mismoDia->sePuede($dias[(int) $p->id] ?? CarbonImmutable::parse($p->created_at), $cierreDeHoy),
            ]);

        // Los conteos son del periodo; la plata (`vendido`, `cobrado`, `por_forma`) respeta estado y pago.
        $entregados = (clone $base())->where('sales.status', 'completed');
        $plata = PlataDelDia::filas($businessId, $desde, $hasta)
            ->when($pago !== 'todos', fn ($f) => $f->whereIn('forma', PlataDelDia::BOLSILLOS[$pago] ?? []))
            ->when(($datos['estado'] ?? 'todos') === 'cancelados', fn ($f) => $f->take(0));
        $cifras = PlataDelDia::cifras($plata);
        $deLaApp = $plata->where('origen', 'app');
        $cuenta = VentasDelNegocio::pedidosEntre($businessId, $desde, $hasta);
        $cerrados = (int) (clone $base())->count();

        return response()->json([
            'periodo' => [
                'desde' => $desde->toDateString(),
                'hasta' => $hasta->toDateString(),
            ],
            'totales' => [
                // Lo que trae la lista, entregados y cancelados: la app publicada lo enseña como «Pedidos».
                'pedidos' => $cerrados,
                'cerrados' => $cerrados,
                'entregados' => (int) (clone $entregados)->count(),
                'cancelados' => (int) (clone $base())->where('sales.status', 'cancelled')->count(),
                // Regla del dueño (2026-12-26) para el tablero: los aceptados, app y mostrador, como el día.
                'aceptados' => $cuenta['total'],
                'aceptados_app' => $cuenta['app'],
                'aceptados_mostrador' => $cuenta['mostrador'],
                // Por el día en que se cancelaron, como «Pedidos hoy»; `cancelados` sigue a la lista.
                'cancelados_aparte' => $cuenta['cancelados'],
                /*
                 * LO VENDIDO, con la definición de `VentasDelNegocio`: los
                 * pedidos entregados (sin el domicilio, que es del
                 * domiciliario) y las ventas del mostrador cobradas. Es la
                 * misma cifra que «Ventas hoy», Ingresos y Cuánto te queda.
                 * `ventas` cuenta las dos; `entregados`, solo los pedidos.
                 */
                'vendido' => $cifras['vendido'],
                'vendido_app' => round((float) $deLaApp->sum('vendido'), 2),
                'vendido_mostrador' => round((float) $plata->where('origen', 'pos')->sum('vendido'), 2),
                // `vendido` ya resta lo devuelto en el periodo, por el día de la devolución.
                'vendido_antes_de_devoluciones' => $cifras['vendido_antes_de_devoluciones'],
                'devoluciones' => $cifras['devoluciones'],
                // Lo que de verdad pagaron, con domicilio; `por_forma` lo reparte y suma lo mismo.
                'cobrado' => $cifras['cobrado'],
                'por_forma' => $cifras['por_forma'],
                'ventas' => $cifras['pedidos'] + $cifras['ventas_mostrador'],
                'ventas_en_mostrador' => $cifras['ventas_mostrador'],
                /*
                 * CUÁNTOS LLEGARON A TIEMPO, y sobre cuántos se puede decir.
                 *
                 * Solo cuentan los que tienen las dos marcas —cuándo salió y
                 * cuándo se entregó— y un plazo prometido congelado. Los
                 * viejos no las tienen, y un «100 % a tiempo» calculado sobre
                 * tres pedidos de cuarenta sería una cifra inventada. Por eso
                 * viaja también `medidos`: la pantalla solo enseña el
                 * porcentaje cuando hay sobre qué.
                 */
                'a_tiempo' => $this->aTiempo((clone $entregados)),
            ],
            'pedidos' => $pedidos,
            // Las cifras del periodo sin filtros, con la definición del Cierre y de Tu plata.
            'cifras' => CifrasDeLaTienda::de($businessId, $desde, $hasta),
        ]);
    }

    /**
     * Cuántos de los entregados cumplieron el plazo prometido.
     *
     * Devuelve `null` en `porcentaje` cuando no hay ninguno medible: decir
     * «0 %» sobre cero pedidos con marcas es afirmar algo que no se sabe.
     */
    private function aTiempo($entregados): array
    {
        $medibles = (clone $entregados)->withoutEagerLoads()
            ->join('sale_fulfillments as f', 'f.sale_id', '=', 'sales.id')
            ->whereNotNull('f.dispatched_at')
            ->whereNotNull('f.fulfilled_at')
            ->whereNotNull('f.promised_minutes')
            ->toBase()
            ->get(['f.dispatched_at', 'f.fulfilled_at as delivery_date', 'f.promised_minutes']);

        if ($medibles->isEmpty()) {
            return ['medidos' => 0, 'a_tiempo' => 0, 'porcentaje' => null];
        }

        $aTiempo = $medibles->filter(function ($o) {
            $minutos = Carbon::parse($o->dispatched_at)
                ->diffInMinutes(Carbon::parse($o->delivery_date), false);

            return $minutos >= 0 && $minutos <= (int) $o->promised_minutes;
        })->count();

        return [
            'medidos' => $medibles->count(),
            'a_tiempo' => $aTiempo,
            'porcentaje' => (int) round(($aTiempo / $medibles->count()) * 100),
        ];
    }

    /**
     * El rango pedido, acotado.
     *
     * Por defecto, la semana en curso: es la pregunta que más se hace y la
     * que el panel puede contestar sin que nadie escriba una fecha.
     */
    private function ventana(array $datos): array
    {
        $hasta = isset($datos['hasta'])
            ? Carbon::parse($datos['hasta'])->endOfDay()
            : now()->endOfDay();

        $desde = isset($datos['desde'])
            ? Carbon::parse($datos['desde'])->startOfDay()
            : now()->startOfWeek()->startOfDay();

        // Al revés se corrige en vez de devolver vacío: es un error de dedo,
        // no una consulta sin resultados.
        if ($desde->gt($hasta)) {
            [$desde, $hasta] = [$hasta->copy()->startOfDay(), $desde->copy()->endOfDay()];
        }

        if ($desde->diffInDays($hasta) > self::DIAS_MAXIMOS) {
            $desde = $hasta->copy()->subDays(self::DIAS_MAXIMOS)->startOfDay();
        }

        return [$desde, $hasta];
    }
}
