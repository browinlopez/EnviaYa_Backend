<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AsignarDomiciliarioAlPedidoRequest;
use App\Http\Requests\Admin\MoverEstadoDelPedidoRequest;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Queries\FichaDelPedido;
use App\Queries\PedidosDelPanel;
use App\Queries\TorreDeControl;
use App\Services\Ajustes;
use App\Services\AvisosDeLaCentral;
use App\Services\CancelacionDelPedido;
use App\Services\ReglasDeDespacho;
use App\Services\Ventas\CicloDeLaVenta;
use App\Support\ListadoPaginado;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

        // El panel pinta «#24»: con el numeral se busca ese pedido, no todo lo que contenga 24.
        if (preg_match('/^#\s*(\d+)$/', trim((string) $request->query('search', '')), $m)) {
            $q->where('o.orderSales_id', (int) $m[1]);
            $request->query->set('search', '');
        }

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

        // Sin rango del calendario se mantiene el «últimos N días»; el día final se incluye completo.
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

        // Pago, historia con autor, cancelación, chat y avisos: seguir el pedido sin salir de la ficha.
        foreach ((new FichaDelPedido)->de((int) $id) as $campo => $valor) {
            $orden->{$campo} = $valor;
        }

        return response()->json($orden);
    }

    // La central salta la PROPIEDAD (por eso no pasa por el Gate moverA) pero respeta la INTEGRIDAD.

    // Sirve al primer despacho, al cambio en la calle y a recolocar el huérfano de un bloqueado.
    public function asignarDomiciliario(AsignarDomiciliarioAlPedidoRequest $request, $id, CicloDeLaVenta $ciclo, ReglasDeDespacho $reglas, AvisosDeLaCentral $avisos)
    {
        $datos = $request->validated();

        $domiciliario = Domiciliary::find((int) $datos['domiciliary_id']);
        abort_if(! $domiciliario, 422, 'Ese domiciliario no existe.');

        $autor = (int) $request->user()?->user_id ?: null;
        $anterior = null;

        try {
            $resultado = DB::transaction(function () use ($id, $domiciliario, $ciclo, $reglas, $autor, $datos, &$anterior) {
                $order = OrdersSales::lockForUpdate()->sinBorrador()->find((int) $id);
                abort_if(! $order, 404, 'El pedido no existe.');

                // La central salta la PROPIEDAD, no la INTEGRIDAD: papeles, cupo, efectivo y vínculo mandan.
                if ($impedimento = $reglas->impedimento($order, $domiciliario)) {
                    return $impedimento;
                }

                // Quien lo llevaba antes, para avisarle que ya no es suyo.
                $anterior = $order->domiciliary?->user_id !== null ? (int) $order->domiciliary->user_id : null;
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
        $avisos->asignado($resultado, $domiciliario, $anterior);

        return response()->json([
            'message' => "Pedido asignado a {$nombre}.",
            'order' => $this->filaDelPanel((int) $id),
        ]);
    }

    // El despacho (→ en camino) necesita domiciliario, así que va por `asignarDomiciliario`.
    public function moverEstado(MoverEstadoDelPedidoRequest $request, $id, CicloDeLaVenta $ciclo, CancelacionDelPedido $cancelaciones, AvisosDeLaCentral $avisos)
    {
        $datos = $request->validated();

        $autor = (int) $request->user()?->user_id ?: null;
        $destino = (int) $datos['state'];

        if ($destino === OrdersSales::CANCELADO) {
            return $this->cancelar((int) $id, (int) $autor, $datos['motivo'] ?? null, $cancelaciones);
        }

        try {
            [$order, $paso, $domi] = DB::transaction(function () use ($id, $destino, $datos, $ciclo, $autor) {
                $order = OrdersSales::lockForUpdate()->sinBorrador()->find((int) $id);
                abort_if(! $order, 404, 'El pedido no existe.');

                $estado = (int) $order->state;
                $domi = $order->domiciliary?->user_id !== null ? (int) $order->domiciliary->user_id : null;

                if ($estado === OrdersSales::NUEVO && $destino === OrdersSales::PREPARANDO) {
                    $ciclo->aceptar($order, $autor);
                    $paso = 'aceptado';
                } elseif ($estado === OrdersSales::EN_CAMINO && $destino === OrdersSales::PREPARANDO) {
                    $ciclo->devolverALaTienda($order, $autor, trim((string) ($datos['motivo'] ?? '')) ?: 'Devuelto por la central');
                    $paso = 'devuelto';
                } elseif ($destino === OrdersSales::ENTREGADO && in_array($estado, [OrdersSales::PREPARANDO, OrdersSales::EN_CAMINO], true)) {
                    $pagaCon = isset($datos['paga_con']) ? (float) $datos['paga_con'] : null;

                    if ($pagaCon !== null && $pagaCon < $order->aCobrarEnLaPuerta()) {
                        throw new \RuntimeException('Con eso no alcanza: hay que cobrar $'.number_format($order->aCobrarEnLaPuerta(), 0, ',', '.').'.');
                    }

                    $ciclo->entregar($order, $autor, $pagaCon, 'manual');
                    $paso = 'entregado';
                } else {
                    throw new \RuntimeException('No se puede pasar de '.$this->nombreEstado($estado).' a '.$this->nombreEstado($destino).'.');
                }

                return [$order, $paso, $domi];
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Fuera de la transacción: el aviso no debe salir si el cambio no quedó guardado.
        match ($paso) {
            'aceptado' => $avisos->aceptado($order),
            'devuelto' => $avisos->devuelto($order, $domi),
            'entregado' => $avisos->entregado($order, $domi),
        };

        return response()->json([
            'message' => 'Estado del pedido actualizado.',
            'order' => $this->filaDelPanel((int) $id),
        ]);
    }

    // Como la app y el panel: revierte el fiado, aparta la devolución del pago en línea y avisa.
    private function cancelar(int $id, int $autor, ?string $motivo, CancelacionDelPedido $cancelaciones): JsonResponse
    {
        $order = OrdersSales::sinBorrador()->find($id);
        abort_if(! $order, 404, 'El pedido no existe.');

        $estado = (int) $order->state;

        if (! in_array($estado, OrdersSales::ACTIVOS, true)) {
            return response()->json(['message' => 'No se puede pasar de '.$this->nombreEstado($estado).' a cancelado.'], 422);
        }

        $hecho = $cancelaciones->cancelar($order, $autor, CancelacionDelPedido::CENTRAL, $motivo, OrdersSales::ACTIVOS);

        if ($hecho['ya_estaba'] || $hecho['cambio']) {
            return response()->json(['message' => 'El pedido cambió mientras tanto. Vuelve a cargarlo.'], 422);
        }

        $devolucion = match ($hecho['devolucion']) {
            null => '',
            'manual' => ' El cliente pagó en línea: hay que devolverle la plata a mano en Bold. Míralo en Pagos.',
            default => ' El cliente pagó en línea: se le devuelve la plata.',
        };

        return response()->json([
            'message' => 'Estado del pedido actualizado.'.$devolucion,
            'order' => $this->filaDelPanel($id),
        ]);
    }

    // Devuelve el centro del mapa (promedio de las motos) para que el panel encuadre sin calcularlo.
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
