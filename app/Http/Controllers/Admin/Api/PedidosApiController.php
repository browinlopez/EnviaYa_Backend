<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Queries\PedidosDelPanel;
use App\Queries\TorreDeControl;
use App\Services\Ajustes;
use App\Services\Avisos;
use App\Services\ReglasDeDespacho;
use App\Services\Ventas\CicloDeLaVenta;
use App\Support\ListadoPaginado;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PedidosApiController extends Controller
{
    /**
     * Horas sin avanzar tras las que un pedido activo "pide atención".
     *
     * Vivía SOLO en el navegador, así que el filtro de atascados únicamente
     * veía lo que ya estaba cargado. Al pasar el filtrado al servidor tuvo que
     * venirse acá, que además es donde debía estar: la regla la aplica quien
     * consulta la base, y el panel se limita a repetirla en la insignia.
     *
     * Ya no es una constante: se ajusta desde el panel. Cuántas horas son
     * "demasiadas" depende de la ciudad y de la hora del día, y era una decisión
     * de operación que exigía un despliegue para cambiarse.
     */
    private function horasEstancado(): int
    {
        return (int) Ajustes::valor('operacion.horas_estancado');
    }

    /**
     * Pedidos, paginados en el servidor.
     *
     * Es el listado que crece sin techo: cada pedido que entra se queda para
     * siempre. Devolverlos todos funcionaba con nueve y se vuelve inusable con
     * cincuenta mil.
     *
     * Los FILTROS y los INDICADORES viven acá y no en el navegador. Es lo que
     * faltaba para poder paginar de verdad: mientras el panel sumaba lo que le
     * llegaba, servirle una página de 25 habría dejado "ingresos entregados"
     * mostrando el total de esas 25 como si fuera el del mes. En una pantalla
     * de dinero eso no es un dato incompleto, es un dato falso.
     */
    public function orders(Request $request)
    {
        $q = (new PedidosDelPanel)->ordenesBase();
        $this->filtrarPedidos($q, $request);

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['bu.name', 'b.name', 'du.name', 'o.pedido_texto'],
            ordenables: [
                'orderSales_id' => 'o.orderSales_id',
                'sale_date' => 'o.sale_date',
                'total' => 'o.total',
                'state' => 'o.state',
                'business_name' => 'b.name',
                'buyer_name' => 'bu.name',
            ],
            ordenPorDefecto: 'sale_date',
            resumen: fn ($filtrada) => $this->resumenDePedidos($filtrada),
        ));
    }

    /**
     * Los filtros de la pantalla de pedidos.
     *
     * `atencion` es el único que no es una comparación directa: un pedido pide
     * atención si está despachado sin repartidor o si lleva demasiado sin
     * avanzar. Estaba calculado en el navegador y por eso el filtro solo veía
     * la página cargada; acá alcanza a todo el histórico, que es donde están
     * los que llevan días atascados.
     */
    private function filtrarPedidos($q, Request $request): void
    {
        if ($negocio = (int) $request->query('business_id')) {
            $q->where('o.busines_id', $negocio);
        }

        $domiciliario = $request->query('domiciliary_id');

        if ($domiciliario === 'sin') {
            $q->whereNull('o.domiciliary_id');
        } elseif ((int) $domiciliario) {
            $q->where('o.domiciliary_id', (int) $domiciliario);
        }

        // Rango de fechas del calendario del panel (desde/hasta, ISO). Incluye el
        // día final completo. Si no llega el rango, se mantiene el «últimos N días».
        $desde = $request->query('desde');
        $hasta = $request->query('hasta');
        if ($desde && $hasta) {
            $q->whereBetween('o.sale_date', [
                Carbon::parse($desde)->startOfDay(),
                Carbon::parse($hasta)->endOfDay(),
            ]);
        } elseif ($dias = (int) $request->query('days')) {
            $q->where('o.sale_date', '>=', Carbon::now()->subDays($dias));
        }

        $limite = Carbon::now()->subHours($this->horasEstancado());

        match ($request->query('state_group')) {
            'activos' => $q->whereIn('o.state', OrdersSales::ACTIVOS),
            'entregados' => $q->where('o.state', OrdersSales::ENTREGADO),
            'sin_pago' => $q->whereNotExists(fn ($sub) => (new PedidosDelPanel)->pagoAprobado($sub)),
            'atencion' => $q->whereIn('o.state', OrdersSales::ACTIVOS)
                ->where(fn ($sub) => $sub
                    ->where(fn ($x) => $x->where('o.state', 2)->whereNull('o.domiciliary_id'))
                    ->orWhere('o.sale_date', '<', $limite)),
            default => null,
        };
    }

    /** Indicadores de la pantalla, sobre TODO lo filtrado. */
    private function resumenDePedidos($q): array
    {
        $entregado = OrdersSales::ENTREGADO;
        $activos = implode(',', OrdersSales::ACTIVOS);
        $limite = Carbon::now()->subHours($this->horasEstancado())->toDateTimeString();

        $r = ListadoPaginado::soloAgregados($q, "
            COUNT(*) as total,
            SUM(CASE WHEN o.state IN ({$activos}) THEN 1 ELSE 0 END) as activas,
            SUM(CASE WHEN o.state IN ({$activos})
                      AND ((o.state = 2 AND o.domiciliary_id IS NULL)
                           OR o.sale_date < ?) THEN 1 ELSE 0 END) as atencion,
            COALESCE(SUM(CASE WHEN o.state = {$entregado} THEN o.total ELSE 0 END), 0) as ingresos,
            COALESCE(SUM(CASE WHEN o.state = {$entregado} THEN o.domicilio ELSE 0 END), 0) as domicilios,
            COALESCE(SUM(CASE WHEN o.state = {$entregado} THEN o.domiciliary_fee ELSE 0 END), 0) as comisiones
        ", [$limite]);

        return [
            'total' => (int) ($r->total ?? 0),
            'activas' => (int) ($r->activas ?? 0),
            'atencion' => (int) ($r->atencion ?? 0),
            'ingresos' => round((float) ($r->ingresos ?? 0), 2),
            'domicilios' => round((float) ($r->domicilios ?? 0), 2),
            'comisiones' => round((float) ($r->comisiones ?? 0), 2),
        ];
    }

    public function showOrder($id)
    {
        $orden = (new PedidosDelPanel)->ordenesBase()->where('o.orderSales_id', (int) $id)->first();
        abort_if(! $orden, 404, 'El pedido no existe.');

        // Por el modelo: la unidad, la cantidad y el precio efectivo de la línea los traduce él.
        $orden->items = OrdersSalesDetail::with('product:id,name')->where('sale_id', (int) $id)->orderBy('id')->get()
            ->map(fn (OrdersSalesDetail $l) => [
                'orderDet_id' => $l->id, 'product_id' => $l->product_id, 'amount' => $l->amount,
                'unit_price' => $l->unit_price, 'name' => $l->product->name ?? $l->product_name,
                'line_total' => $l->line_total, 'sale_unit' => $l->sale_unit, 'pedido_por' => $l->pedido_por,
                'qty_requested' => $l->qty_requested, 'qty_final' => $l->qty_final,
            ]);

        return response()->json($orden);
    }

    /* ==================================================================
       INTERVENCIÓN DE LA CENTRAL

       El panel NO era un espejo por capricho: la Policy del pedido deja
       mover el estado solo al negocio y al domiciliario. Pero el sistema se
       contradecía —al bloquear a un repartidor avisaba de los pedidos que le
       quedaban colgados y no daba forma de recolocarlos—. Estos dos endpoints
       le dan a la central la palanca que faltaba: reasignar el domiciliario y
       mover el estado. Saltan la regla de PROPIEDAD (por eso no pasan por el
       Gate `moverA`, que solo conoce tienda y domiciliario), pero respetan las
       de INTEGRIDAD: las transiciones legales y las reglas de despacho
       (papeles, cupo, efectivo, vínculo). La puerta es el permiso de gestión
       del módulo, no la propiedad del pedido.
       ================================================================== */

    /**
     * Asignar o reasignar el domiciliario de un pedido (primer despacho,
     * cambio en la calle o recolocar un huérfano).
     */
    public function asignarDomiciliario(Request $request, $id, CicloDeLaVenta $ciclo, ReglasDeDespacho $reglas)
    {
        $datos = $request->validate([
            'domiciliary_id' => ['required', 'integer'],
            'minutos' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ]);

        $domiciliario = Domiciliary::find((int) $datos['domiciliary_id']);
        abort_if(! $domiciliario, 422, 'Ese domiciliario no existe.');

        $autor = (int) $request->user()?->user_id ?: null;

        try {
            $resultado = DB::transaction(function () use ($id, $domiciliario, $ciclo, $reglas, $autor, $datos) {
                $order = OrdersSales::lockForUpdate()->sinBorrador()->find((int) $id);
                abort_if(! $order, 404, 'El pedido no existe.');

                // La central salta la PROPIEDAD, no la INTEGRIDAD: papeles, cupo,
                // efectivo y vínculo del domiciliario siguen mandando.
                if ($impedimento = $reglas->impedimento($order, $domiciliario)) {
                    return $impedimento;
                }

                $ciclo->asignarDomiciliario($order, $domiciliario, $autor, $datos['minutos'] ?? null);

                return $order;
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // ReglasDeDespacho devolvió el impedimento con su motivo y sus cifras.
        if (! $resultado instanceof OrdersSales) {
            return response()->json($resultado, 422);
        }

        $nombre = $domiciliario->user?->name ?: 'un domiciliario';

        if ($comprador = $resultado->buyer?->user_id) {
            Avisos::para($comprador, 'pedido_reasignado', "Tu pedido de {$resultado->business->name} va en camino con {$nombre}.", ['order_id' => $resultado->id]);
        }

        return response()->json([
            'message' => "Pedido asignado a {$nombre}.",
            'order' => $this->filaDelPanel((int) $id),
        ]);
    }

    /**
     * Mover el estado del pedido respetando las transiciones legales. El
     * despacho (→ en camino) necesita domiciliario: va por `asignarDomiciliario`.
     */
    public function moverEstado(Request $request, $id, CicloDeLaVenta $ciclo)
    {
        $datos = $request->validate([
            'state' => ['required', 'integer', Rule::in([OrdersSales::PREPARANDO, OrdersSales::ENTREGADO, OrdersSales::CANCELADO])],
            'motivo' => ['nullable', 'string', 'max:500'],
            'paga_con' => ['nullable', 'numeric', 'min:0'],
        ]);

        $autor = (int) $request->user()?->user_id ?: null;
        $destino = (int) $datos['state'];

        try {
            DB::transaction(function () use ($id, $destino, $datos, $ciclo, $autor) {
                $order = OrdersSales::lockForUpdate()->sinBorrador()->find((int) $id);
                abort_if(! $order, 404, 'El pedido no existe.');

                $estado = (int) $order->state;

                if ($estado === OrdersSales::NUEVO && $destino === OrdersSales::PREPARANDO) {
                    $ciclo->aceptar($order);
                } elseif ($estado === OrdersSales::EN_CAMINO && $destino === OrdersSales::PREPARANDO) {
                    $ciclo->devolverALaTienda($order, $autor, trim((string) ($datos['motivo'] ?? '')) ?: 'Devuelto por la central');
                } elseif ($destino === OrdersSales::ENTREGADO && in_array($estado, [OrdersSales::PREPARANDO, OrdersSales::EN_CAMINO], true)) {
                    $pagaCon = isset($datos['paga_con']) ? (float) $datos['paga_con'] : null;

                    if ($pagaCon !== null && $pagaCon < (float) $order->total) {
                        throw new \RuntimeException('Con eso no alcanza: el pedido es de $'.number_format((float) $order->total, 0, ',', '.').'.');
                    }

                    $ciclo->entregar($order, $autor, $pagaCon, 'manual');
                } elseif ($destino === OrdersSales::CANCELADO && in_array($estado, OrdersSales::ACTIVOS, true)) {
                    $ciclo->cancelar($order, $autor, $datos['motivo'] ?? null);
                } else {
                    throw new \RuntimeException('No se puede pasar de '.$this->nombreEstado($estado).' a '.$this->nombreEstado($destino).'.');
                }
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Estado del pedido actualizado.',
            'order' => $this->filaDelPanel((int) $id),
        ]);
    }

    /**
     * TORRE DE CONTROL: las entregas en ruta que comparten ubicación ahora mismo.
     *
     * Lo que la central necesita mirar en vivo, no el directorio de domiciliarios.
     * Se refresca por sondeo desde el panel; devuelve también el centro del mapa
     * (el promedio de las motos) para encuadrar sin que el panel lo calcule.
     */
    public function torre(Request $request, TorreDeControl $torre)
    {
        $enRuta = $torre->enRuta(
            $request->integer('business_id') ?: null,
            $request->integer('municipality_id') ?: null,
        )->map(function ($p) {
            // Cuánto lleva el pedido abierto, para el semáforo del que va tarde.
            $p->minutes = (int) Carbon::parse($p->sale_date)->diffInMinutes(now());

            return $p;
        });

        $conPos = $enRuta->filter(fn ($p) => $p->courier_lat !== null);
        $centro = $conPos->isEmpty() ? null : [
            'lat' => round($conPos->avg(fn ($p) => (float) $p->courier_lat), 6),
            'lng' => round($conPos->avg(fn ($p) => (float) $p->courier_lng), 6),
        ];

        return response()->json([
            'orders' => $enRuta->values(),
            'center' => $centro,
            'as_of' => now()->toIso8601String(),
        ]);
    }

    /** La fila del pedido tal como la pinta el listado, para refrescar la pantalla. */
    private function filaDelPanel(int $id): ?object
    {
        return (new PedidosDelPanel)->ordenesBase()->where('o.orderSales_id', $id)->first();
    }

    private function nombreEstado(int $estado): string
    {
        return [
            OrdersSales::NUEVO => 'nuevo',
            OrdersSales::PREPARANDO => 'en preparación',
            OrdersSales::EN_CAMINO => 'en camino',
            OrdersSales::ENTREGADO => 'entregado',
            OrdersSales::CANCELADO => 'cancelado',
            OrdersSales::DEVOLVIENDO => 'en devolución',
        ][$estado] ?? "estado {$estado}";
    }
}
