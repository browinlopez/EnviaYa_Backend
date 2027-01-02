<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\IngresosDelNegocioRequest;
use App\Http\Requests\Order\PedidosDelNegocioRequest;
use App\Http\Requests\Order\PedidosDelUsuarioRequest;
use App\Http\Requests\Order\UltimosPedidosRequest;
use App\Http\Resources\Negocio\NegocioDelPedidoResource;
use App\Http\Resources\Pedido\PedidoDeLaAppResource;
use App\Http\Resources\Pedido\PedidoDelCompradorResource;
use App\Http\Resources\Pedido\PosicionDelDomiciliarioResource;
use App\Models\Business;
use App\Models\Buyer\Buyer;
use App\Models\Order\OrderGeolocation;
use App\Models\Order\OrdersSales;
use App\Models\User;
use App\Queries\CifrasDeLaTienda;
use App\Queries\NovedadesDelTablero;
use App\Queries\PlataDelDia;
use App\Queries\VentasDelNegocio;
use App\Services\CuadreDeCaja;
use App\Support\PaginaOpcional;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ConsultaDePedidosController extends Controller
{
    use ComprobarPertenencia;

    // Función para obtener todas las órdenes de un usuario
    public function ordersUser(PedidosDelUsuarioRequest $request)
    {
        // Ids correlativos: con uno ajeno se leía el historial, direcciones y domiciliario de otro.
        if ($no = $this->negarCuentaAjena($request, $request->user_id)) {
            return $no;
        }

        $buyer = Buyer::where('user_id', $request->user_id)->first();

        if (! $buyer) {
            return response()->json([
                'message' => 'Usuario comprador no encontrado',
            ], 404);
        }

        $consulta = OrdersSales::where('sales.buyer_id', $buyer->id)
            ->confirmados()
            ->with('details.product.category', 'business.municipality', 'promotions', 'payments', 'pagoConSaldo', 'address.municipality.department.country', 'address.department', 'address.alias', 'domiciliary.user');
        $formatear = fn ($orders) => $orders->map(fn ($order) => (new PedidoDelCompradorResource($order))->resolve());

        // Por páginas, del más nuevo al más viejo: la primera página es lo que se está esperando.
        if (PaginaOpcional::pideTanda($request)) {
            $pagina = PaginaOpcional::porPaginas($request, $consulta->orderByDesc('sales.id'));
            $orders = $pagina['data'];
            OrdersSales::precargarResenas($orders);

            return response()->json(['message' => 'Órdenes encontradas', 'data' => $formatear($orders)->values()->all(), 'meta' => $pagina['meta']]);
        }

        $orders = $consulta->orderBy('sales.id')->get();
        OrdersSales::precargarResenas($orders);

        return response()->json([
            'message' => 'Órdenes encontradas',
            'orders' => $formatear($orders),
        ]);
    }

    // El bolsillo del bono de bienvenida y los cupones que paga VeciPa'Ya en «Cómo te pagaron».
    public const LO_PUSO_VECIPAYA = "Bono de VeciPa'Ya";

    // Lo que el cliente pagó de lo que debía: entra el día del abono (decisión del 2026-12-30).
    public const ABONOS_AL_FIADO = 'Abonos al fiado';

    // Lo pagado con saldo a favor: la tienda ya tenía esa plata desde la devolución.
    public const CON_SALDO_A_FAVOR = 'Con saldo a favor';

    public function ordersBusiness(PedidosDelNegocioRequest $request)
    {

        /*
         * Un identificador en el cuerpo es una sugerencia, no una
         * credencial: son correlativos. Sin esto, con la cuenta de un
         * comprador se leian los pedidos de cualquier tienda.
         */
        if ($no = $this->negarNegocioAjeno($request, $request->business_id)) {
            return $no;
        }

        $business = Business::find($request->business_id);

        if (! $business) {
            return response()->json([
                'message' => 'Negocio no encontrado',
            ], 404);
        }

        // Precargamos relaciones necesarias
        /*
         * Sin los que esperan un pago en línea.
         *
         * No filtraba nada: un pago rechazado dejaba el pedido en la lista de
         * la tienda —y con aviso en vivo—, así que el tendero podía ponerse a
         * preparar comida que nadie pagó. Y cada reintento dejaba otro.
         */
        /*
         * EL TABLERO ES LO DE AHORA, NO EL ARCHIVO.
         *
         * Esta consulta traía TODOS los pedidos confirmados del negocio desde
         * que abrió. Mientras la tienda tenía diez no se notaba; con una que
         * vende, la respuesta crece sin tope y el tablero acaba pintando
         * entregas de hace meses bajo un rótulo que dice «hoy».
         *
         * Los abiertos —sin aceptar, preparando, en camino— van completos: un
         * pedido sin aceptar de hace seis meses SIGUE sin aceptar y esconderlo
         * por viejo sería esconder el problema. Los cerrados —entregado y
         * cancelado— se acotan al día, que es lo que el tendero mira ahí: si
         * le pagaron y si hace falta el comprobante. El resto vive en el
         * historial, que tiene su propia pantalla y su filtro de fechas.
         */
        /*
         * CON PERIODO (el panel), todo se acota a él: lo que entró desde el
         * inicio del día, de la semana o del mes, y lo cerrado en ese mismo
         * rango. Así el tablero no acumula pedidos viejos. Sin periodo (la
         * app), lo de siempre: lo abierto entero y lo cerrado de hoy.
         */
        $desde = match ($request->input('periodo')) {
            'hoy' => now()->startOfDay(),
            'semana' => now()->startOfWeek(),
            'mes' => now()->startOfMonth(),
            default => null,
        };
        $hasta = match ($request->input('periodo')) {
            'hoy' => now()->addDay()->startOfDay(),
            'semana' => now()->endOfWeek()->addSecond(),
            'mes' => now()->endOfMonth()->addSecond(),
            default => null,
        };

        // Un rango a mano manda sobre el periodo: del inicio de `desde` al
        // final de `hasta` (o de ese mismo día si no se dice).
        if ($request->filled('desde')) {
            $desde = Carbon::parse($request->input('desde'))->startOfDay();
            $hasta = Carbon::parse($request->input('hasta') ?? $request->input('desde'))
                ->addDay()->startOfDay();
        }

        $estado = '('.OrdersSales::ESTADO_SQL.')';
        $activos = implode(', ', OrdersSales::ACTIVOS);
        $orders = OrdersSales::where('sales.business_id', $business->id)
            ->confirmados()
            ->conEntrega()
            ->orderBy('sales.id')
            ->where(function ($q) use ($desde, $hasta, $estado, $activos) {
                $q->where(function ($a) use ($desde, $hasta, $estado, $activos) {
                    $a->whereRaw("{$estado} IN ({$activos})");
                    // Por su día; con hoy dentro, también lo aceptado y sin terminar de antes: no se pierde.
                    if ($desde) {
                        $llegaAHoy = $desde->lessThanOrEqualTo(now()) && ($hasta === null || $hasta->greaterThan(now()));
                        $a->where(fn ($r) => $r->where(fn ($d) => VentasDelNegocio::delDia($d, $desde, $hasta))
                            ->when($llegaAHoy, fn ($o) => $o->orWhere(fn ($v) => $v->where(fn ($x) => VentasDelNegocio::antesDelDia($x, $desde))
                                ->whereRaw('('.OrdersSales::ESTADO_SQL.') IN ('.implode(', ', VentasDelNegocio::EN_CURSO).')'))));
                    }
                })
                    ->orWhere(fn ($q2) => $q2->whereRaw("{$estado} = ?", [OrdersSales::ENTREGADO])
                        ->where($this->cerradoDesde('sales.completed_at', $desde, $hasta)))
                    ->orWhere(fn ($q2) => $q2->whereRaw("{$estado} = ?", [OrdersSales::CANCELADO])
                        ->where($this->cerradoDesde('sales.cancelled_at', $desde, $hasta)));
            })
            // La lista la declara el presentador, que es quien las lee: esta
            // copia se habia quedado sin `domiciliary.user` y cargaba el
            // repartidor de uno en uno.
            ->with(PedidoDeLaAppResource::relaciones());

        // Por páginas, los conteos del tablero salen de la base sobre todo lo filtrado, no de la página.
        $pagina = null;
        if (PaginaOpcional::pideTanda($request)) {
            $porEstado = (clone $orders)->withoutEagerLoads()->toBase()->reorder()
                ->select(DB::raw("{$estado} as estado"), DB::raw('COUNT(*) as n'))->groupBy('estado')->pluck('n', 'estado');
            $pagina = PaginaOpcional::porPaginas($request, $orders);
            $orders = $pagina['data'];
        } else {
            $orders = $orders->get();
        }

        // Datos del business, solo una vez
        $businessData = (new NegocioDelPedidoResource($business))->resolve();

        $novedades = NovedadesDelTablero::de($orders);
        PedidoDeLaAppResource::precargar($orders);
        $formattedOrders = $orders->map(
            fn ($order) => (new PedidoDeLaAppResource($order))->resolve() + ['novedad' => $novedades[(int) $order->id] ?? null]
        );

        // La plata con la regla única (creación de la venta, en Bogotá): el panel no suma tarjetas.
        $finDelTablero = ($hasta ?? now()->addDay()->startOfDay())->copy()->subSecond();
        $plata = PlataDelDia::filas((int) $business->id, $desde ?? now()->startOfDay(), $finDelTablero)->where('origen', 'app');

        $cuantos = fn (array $estados) => $pagina === null
            ? $orders->filter(fn ($o) => in_array($o->state, $estados, true))->count()
            : (int) collect($estados)->sum(fn ($e) => (int) ($porEstado[$e] ?? 0));

        return response()->json([
            'message' => 'Órdenes del negocio encontradas',
            'business' => $businessData,  // incluimos business una sola vez
        ] + ($pagina === null ? ['orders' => $formattedOrders] : ['data' => $formattedOrders->values()->all(), 'meta' => $pagina['meta']]) + [
            'totales' => [
                // Los aceptados del tablero y los cancelados aparte: los nuevos no suman a ninguno.
                'aceptados' => $cuantos(VentasDelNegocio::ACEPTADOS),
                'cancelados' => $cuantos([OrdersSales::CANCELADO]),
                'entregados' => (int) $plata->sum('n'),
                'vendido' => round((float) $plata->sum('vendido'), 2),
                'cobrado' => round((float) $plata->sum('cobrado'), 2),
            ],
        ]);
    }

    public function incomeBusiness(IngresosDelNegocioRequest $request)
    {

        /*
         * Un identificador en el cuerpo es una sugerencia, no una
         * credencial: son correlativos. Sin esto, con la cuenta de un
         * comprador se leian los pedidos de cualquier tienda.
         */
        if ($no = $this->negarNegocioAjeno($request, $request->business_id)) {
            return $no;
        }

        $negocio = (int) $request->business_id;

        // Una sola definición (`CifrasDeLaTienda`): la misma del Cierre, Tu plata y el Historial.
        $cifras = fn ($desde, $hasta) => CifrasDeLaTienda::de($negocio, Carbon::parse($desde), Carbon::parse($hasta));
        $cuantas = fn (array $c) => (int) $c['pedidos'] + (int) $c['ventas_mostrador'];
        // De esas, las devueltas del todo: la pantalla dice «2 ventas · 2 devueltas».
        $devueltas = fn (array $c) => (int) $c['pedidos_devueltos'] + (int) $c['ventas_mostrador_devueltas'];
        // El ticket es de lo vendido (ya sin lo devuelto), fiado incluido, entre las que quedaron.
        $ticket = fn (array $c) => ($n = $cuantas($c) - $devueltas($c)) > 0 ? round((float) $c['vendido'] / $n, 2) : 0.0;
        // Cómo entró: los bolsillos suman `entro`; lo devuelto sale del bolsillo por donde salió.
        $porMedioDe = fn (array $c) => collect([
            'Efectivo' => $c['por_forma']['efectivo']['total'] - $c['devuelto']['caja'],
            'Pagado en la app' => $c['por_forma']['digital']['app'] - $c['devuelto']['fuera_de_caja_app'],
            'QR o transferencia en el mostrador' => $c['por_forma']['digital']['mostrador'] - $c['devuelto']['fuera_de_caja_mostrador'],
            self::LO_PUSO_VECIPAYA => $c['por_forma']['puso_vecipaya']['total'],
            self::CON_SALDO_A_FAVOR => $c['por_forma']['saldo_a_favor']['total'],
            self::ABONOS_AL_FIADO => $c['abonos'],
        ])->map(fn ($t) => round((float) $t, 2))->filter(fn ($t) => abs($t) >= 0.01)->sortDesc()
            ->map(fn ($total, $medio) => ['medio' => $medio, 'total' => $total])->values()->all();

        $daysOfWeek = [2 => 'Lunes', 3 => 'Martes', 4 => 'Miércoles', 5 => 'Jueves', 6 => 'Viernes', 7 => 'Sábado', 1 => 'Domingo'];

        $currentWeekStart = now()->startOfWeek();
        $currentWeekEnd = (clone $currentWeekStart)->endOfWeek();
        $previousWeekStart = (clone $currentWeekStart)->subWeek();
        $previousWeekEnd = (clone $previousWeekStart)->endOfWeek();

        // Ocho semanas día por día en una pasada: de ahí salen la gráfica, las semanas y sus totales.
        $dias = collect(CifrasDeLaTienda::porDia($negocio, (clone $currentWeekStart)->subWeeks(7), $currentWeekEnd));
        $porDiaDeLaSemana = function (Carbon $inicio) use ($dias, $daysOfWeek) {
            $out = [];
            foreach ($daysOfWeek as $key => $day) {
                $fecha = (clone $inicio)->addDays($key === 1 ? 6 : $key - 2)->toDateString();
                $out[$day] = (float) ($dias[$fecha]['entro'] ?? 0);
            }

            return $out;
        };

        $weeklyIncome = $porDiaDeLaSemana($currentWeekStart);
        $previousWeeklyIncome = $porDiaDeLaSemana($previousWeekStart);
        $currentWeekTotal = round(array_sum($weeklyIncome), 2);
        $previousWeekTotal = round(array_sum($previousWeeklyIncome), 2);
        $difference = $currentWeekTotal - $previousWeekTotal;
        $percentageChange = $previousWeekTotal > 0 ? ($difference / $previousWeekTotal) * 100 : 100;

        $ultimasSemanas = collect(range(7, 0))->map(function ($atras) use ($dias, $currentWeekStart) {
            $inicio = (clone $currentWeekStart)->subWeeks($atras);
            $fin = (clone $inicio)->addDays(6)->toDateString();

            return [
                'inicio' => $inicio->toDateString(),
                'total' => round((float) $dias->filter(fn ($c, $dia) => $dia >= $inicio->toDateString() && $dia <= $fin)->sum('entro'), 2),
            ];
        })->values()->all();

        $month_start = now()->startOfMonth();
        $month_end = (clone $month_start)->endOfMonth();
        $inicioDeHoy = now()->startOfDay();
        $finDeHoy = now()->endOfDay();

        $deHoy = $cifras($inicioDeHoy, $finDeHoy);
        $deLaSemana = $cifras($currentWeekStart, $currentWeekEnd);
        $delMes = $cifras($month_start, $month_end);

        // El rango que elige el dueño: sin fechas es null; tope de 92 días, como el historial.
        $rango = null;

        if ($request->filled('desde') && $request->filled('hasta')) {
            $desde = Carbon::parse($request->desde)->startOfDay();
            $hasta = Carbon::parse($request->hasta)->endOfDay();

            // Al revés se corrige: es un error de dedo, no una consulta vacía.
            if ($desde->gt($hasta)) {
                [$desde, $hasta] = [$hasta->copy()->startOfDay(), $desde->copy()->endOfDay()];
            }

            if ($desde->diffInDays($hasta) > 92) {
                $desde = $hasta->copy()->subDays(92)->startOfDay();
            }

            $delRango = $cifras($desde, $hasta);

            $rango = [
                'desde' => $desde->toDateString(),
                'hasta' => $hasta->toDateString(),
                'total' => (float) $delRango['entro'],
                'ventas' => $cuantas($delRango),
                'ventas_devueltas' => $devueltas($delRango),
                'ticket_promedio' => $ticket($delRango),
                'por_medio' => $porMedioDe($delRango),
                'cifras' => $delRango,
                // Día a día solo si cabe en una pantalla: pasado el mes, treinta barras son una mancha.
                'dia_a_dia' => $desde->diffInDays($hasta) <= 31
                    ? collect(CifrasDeLaTienda::porDia($negocio, $desde, $hasta))
                        ->map(fn ($c, $dia) => ['dia' => $dia, 'total' => (float) $c['entro']])->values()->all()
                    : [],
            ];
        }

        return response()->json([
            'business_id' => $request->business_id,
            'rango' => $rango,

            'week_start' => $currentWeekStart->toDateString(),
            'week_end' => $currentWeekEnd->toDateString(),
            'previous_week_start' => $previousWeekStart->toDateString(),
            'previous_week_end' => $previousWeekEnd->toDateString(),

            // La semana pasada a esta misma altura: el miércoles contra una semana entera siempre pierde.
            'previous_week_to_date' => (float) $cifras($previousWeekStart, now()->subWeek())['entro'],

            'ventas_semana' => $cuantas($deLaSemana),
            'ventas_semana_devueltas' => $devueltas($deLaSemana),
            'ticket_promedio' => $ticket($deLaSemana),
            // Lo que entró hoy, la app y el mostrador: sin lo fiado, con los abonos y sin lo devuelto.
            'hoy' => (float) $deHoy['entro'],
            'ventas_hoy' => $cuantas($deHoy),
            'ventas_hoy_devueltas' => $devueltas($deHoy),
            // De eso, lo que entró en la tienda: ya está DENTRO de `hoy`. Los abonos se pagan en la tienda.
            'hoy_mostrador' => (float) $deHoy['entro_mostrador'],
            'hoy_abonos' => (float) $deHoy['abonos'],
            // De `hoy`, lo que puso VeciPa'Ya (bono de bienvenida y sus cupones): se le paga a la tienda.
            'hoy_puso_vecipaya' => (float) $deHoy['por_forma']['puso_vecipaya']['total'],
            // Lo devuelto hoy, como lo resta el Cierre: «Ventas hoy» debe dar lo mismo en las dos pantallas.
            'hoy_devuelto' => (float) $deHoy['devoluciones'],
            // Lo vendido en efectivo se esconde hasta contar la caja, como en el Cierre: el conteo es a ciegas.
            'hoy_efectivo' => (float) $deHoy['efectivo_neto'],
            // Contada y sin plata nueva después del conteo: si entró plata, vuelve a esconderse hasta recontar.
            'hoy_caja_contada' => $this->cajaContadaHoy($negocio, $inicioDeHoy, $finDeHoy),
            'ultimas_semanas' => $ultimasSemanas,

            'weekly_income' => $weeklyIncome,
            'previous_weekly_income' => $previousWeeklyIncome,

            'current_week_income' => (float) $currentWeekTotal,
            'previous_week_income' => (float) $previousWeekTotal,
            'difference' => (float) $difference,
            'percentage_change' => round($percentageChange, 2),

            'month_start' => $month_start->toDateString(),
            'month_end' => $month_end->toDateString(),
            'monthly_income' => (float) $delMes['entro'],

            'total_income' => (float) $cifras(Carbon::createFromTimestamp(0), $finDeHoy)['entro'],

            // Cómo le pagaron en cada periodo de la pantalla, de mayor a menor.
            'por_medio' => $porMedioDe($deLaSemana),
            'por_medio_hoy' => $porMedioDe($deHoy),
            'por_medio_mes' => $porMedioDe($delMes),
            // Las cifras completas de cada periodo, con la misma definición que el Cierre del día.
            'cifras_hoy' => $deHoy,
            'cifras_semana' => $deLaSemana,
            'cifras_mes' => $delMes,
        ]);
    }

    /**
     * DONDE VA UN DOMICILIARIO, Y QUIEN PUEDE PREGUNTARLO.
     *
     * Esto solo validaba que el `domiciliary_id` existiera. Los identificadores
     * son correlativos, asi que CUALQUIER cuenta con sesion podia pedir la
     * ultima posicion de CUALQUIER domiciliario de la plataforma probando
     * numeros: donde vive, por donde anda, a que hora. Es la clase de dato que
     * no se arregla despues de que salga.
     *
     * Ahora solo pasan tres: el propio domiciliario, el negocio al que reparte
     * --el tendero necesita saber donde va su flota-- y el comprador que tiene
     * un pedido en curso con el. El administrador pasa por su propia puerta,
     * igual que en el resto del proyecto.
     *
     * Un desconocido recibe 403, y no una respuesta vacia: decir «no hay
     * posicion» a quien no deberia estar preguntando es confirmarle que el
     * numero existe.
     */
    private function cajaContadaHoy(int $negocio, Carbon $desde, Carbon $hasta): bool
    {
        $cuadre = app(CuadreDeCaja::class);
        $conteos = $cuadre->conteos($negocio, $desde);

        return $conteos !== [] && ! $cuadre->vencido($negocio, $conteos[0], null, $hasta);
    }

    public function latest(UltimosPedidosRequest $request)
    {
        $data = $request->validated();

        /* La regla vive en `DomiciliaryPolicy::verUbicacion`, por la puerta
           con nombre que la registra: §08 pide Policy o Gate por recurso, y
           esto era un metodo privado de este controlador. */
        abort_unless(
            Gate::allows('ver-ubicacion-del-domiciliario', [(int) $data['domiciliary_id']]),
            403,
            'Esa posicion no es tuya.',
        );

        $last = OrderGeolocation::where('courier_id', $data['domiciliary_id'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($last) {
            return response()->json(
                (new PosicionDelDomiciliarioResource($last))->resolve()
            );
        }

        return response()->json([]); // sin ubicación
    }

    /**
     * Cerrado desde `$desde` (o desde hoy, si no se dice) hasta `$hasta`,
     * mirando esa columna y cayendo a `sale_date` si está vacía.
     *
     * SUSTITUYE A `whereDate(DB::raw('COALESCE($columna, sale_date)'), hoy)`,
     * que es lo que había, y la reescritura importa tanto como los índices que
     * la acompañan. Esta es la secuencia de medidas sobre la base de
     * desarrollo, y las dos primeras conclusiones fueron equivocadas:
     *
     *   1. como estaba                       type=ref    504 filas
     *   2. sargable, SIN los índices nuevos  type=ref    504 filas  <-- nada
     *   3. con los índices, SIN reescribir   type=ref    504 filas  <-- nada
     *   4. las dos cosas juntas              type=range   69 filas
     *
     * O sea que el tablero del tendero —la pantalla que se queda puesta y se
     * refresca sola— abría las 504 filas del histórico del negocio en CADA
     * refresco, y seguiría haciéndolo con cualquiera de los dos arreglos por
     * separado. Con los dos, abre las de hoy.
     *
     * LA EQUIVALENCIA NO SE DEDUJO, SE COMPROBÓ: 280 combinaciones de negocio
     * y día contra la base de desarrollo, las dos formas dan el mismo número
     * en las 280.
     *
     * Medio abierto —`>=` la medianoche y `<` la siguiente— y no `between`
     * hasta `endOfDay()`: el final del día son las 23:59:59.999999 y perder el
     * borde por microsegundos es la clase de fallo que aparece una vez al año.
     *
     * La rama del `IS NULL` conserva el `COALESCE`: un pedido entregado sin
     * `delivery_date` cuenta por su `sale_date`, igual que antes. Va dentro de
     * su propio grupo para que el `OR` no se escape del `AND state = 4`.
     */
    private function cerradoDesde(string $columna, $desde, $hasta = null): callable
    {
        $desde = $desde ?? now()->startOfDay();
        $hasta = $hasta ?? now()->addDay()->startOfDay();

        return function ($q) use ($columna, $desde, $hasta) {
            $q->where(fn ($r) => $r->where($columna, '>=', $desde)
                ->where($columna, '<', $hasta))
                ->orWhere(fn ($r) => $r->whereNull($columna)
                    ->where('sales.created_at', '>=', $desde)
                    ->where('sales.created_at', '<', $hasta));
        };
    }
}
