<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Queries\PedidosDelPanel;
use App\Services\Ajustes;
use App\Support\ListadoPaginado;
use Carbon\Carbon;
use Illuminate\Http\Request;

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
       DOMICILIARIOS
       ================================================================== */
}
