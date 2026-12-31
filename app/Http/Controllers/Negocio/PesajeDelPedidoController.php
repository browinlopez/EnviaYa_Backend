<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Events\OrderStatusUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\RegistrarPesajeRequest;
use App\Http\Resources\Pedido\PedidoResource;
use App\Models\Order\OrdersSales;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Payment\Payment;
use App\Services\Ajustes;
use App\Services\Inventario\InventarioV3;
use App\Services\Ventas\CicloDeLaVenta;
use App\Support\PrecioDeLaLinea;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Facades\DB;

// El tendero pesa lo que va en la bolsa: línea y reserva pasan al peso real; lo cobrado no cambia.
class PesajeDelPedidoController extends Controller
{
    public function __construct(
        private readonly InventarioV3 $inventario,
        private readonly CicloDeLaVenta $ciclo,
    ) {}

    public function registrar(RegistrarPesajeRequest $request)
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $usuarioId = (int) ($request->user()?->user_id);
        $tope = (float) Ajustes::valor('operacion.desvio_peso_max');

        $resultado = DB::transaction(fn () => $this->pesar($request, $businessId, $usuarioId, $tope));

        try {
            broadcast(new OrderStatusUpdated($resultado->fresh()));
        } catch (\Throwable) {
            // El estado del pedido no cambió; el aviso es una cortesía.
        }

        return response()->json([
            'message' => 'Pesaje guardado.',
            'data' => new PedidoResource($resultado->fresh(PedidoResource::relaciones())),
        ]);
    }

    private function pesar(RegistrarPesajeRequest $request, int $businessId, int $usuarioId, float $tope): OrdersSales
    {
        // 404 y no 403: «prohibido» sobre el número de otra tienda confirmaría que existe.
        $pedido = OrdersSales::whereKey((int) $request->input('order_id'))
            ->where('business_id', $businessId)
            ->sinBorrador()
            ->lockForUpdate()
            ->first();

        if (! $pedido) {
            abort(404, 'Ese pedido no es de tu negocio.');
        }

        if ($pedido->weighing_state !== OrdersSales::POR_PESAR) {
            abort(409, $pedido->weighing_state === OrdersSales::PESADO ? 'Este pedido ya se pesó.' : 'Este pedido no lleva productos al peso.');
        }

        if (! in_array($pedido->state, [OrdersSales::NUEVO, OrdersSales::PREPARANDO], true) || $pedido->status !== 'pending') {
            abort(409, 'Este pedido ya salió: no se puede pesar.');
        }

        $lineas = OrdersSalesDetail::where('sale_id', $pedido->id)->get()->keyBy('id');

        foreach ($request->input('lineas') as $entrada) {
            $linea = $lineas[(int) $entrada['orderDet_id']] ?? null;

            if (! $linea || ! $linea->alPeso()) {
                abort(422, 'Una de esas líneas no se vende al peso.');
            }

            $this->pesarLinea($linea, (float) $entrada['qty_final'], $usuarioId, $tope);
        }

        $faltan = OrdersSalesDetail::where('sale_id', $pedido->id)->where('requested_by_unit', 'cantidad')
            ->whereNull('weighed_at')->count();

        if ($faltan > 0) {
            abort(422, $faltan === 1 ? 'Falta pesar un producto de este pedido.' : "Faltan {$faltan} productos de este pedido por pesar.");
        }

        $this->cuadrarElCobro($pedido);
        $pedido->unsetRelation('details');

        // Ya aceptado, con todo pesado la venta queda confirmada (ADR-005 §1, estado 2).
        if ($pedido->accepted_at !== null) {
            $this->ciclo->confirmar($pedido);
        }

        return $pedido;
    }

    private function pesarLinea(OrdersSalesDetail $linea, float $pesado, int $usuarioId, float $tope): void
    {
        $unidad = $linea->sale_unit;
        $pedida = (float) $linea->qty_requested;

        if ($pedida > 0 && $tope > 0 && abs($pesado - $pedida) / $pedida > $tope) {
            // Con el nombre: en un pedido con tres cosas al peso, «pesaste 2 lb» no dice cuál corregir.
            abort(422, sprintf(
                $pesado > $pedida
                    ? '%s: pesaste %s y el cliente pidió %s. Quítale un poco.'
                    : '%s: pesaste %s donde el cliente pidió %s. Si no hay suficiente, llámalo o cancela el pedido.',
                mb_convert_case(mb_strtolower((string) ($linea->product->name ?? 'Un producto')), MB_CASE_TITLE),
                UnidadDeVenta::enPalabras($pesado, $unidad),
                UnidadDeVenta::enPalabras($pedida, $unidad),
            ));
        }

        // Lo apartado no deja tocar la línea: se suelta, se ajusta y se vuelve a apartar con el peso real.
        $importe = (float) $linea->getRawOriginal('line_total');
        $this->inventario->liberar($linea->id);

        // Como al pedir: unas milésimas de cantidad dejan el importe exacto y lo cobrado sigue alcanzando.
        [$precio, $cantidad] = PrecioDeLaLinea::pactado($importe, round($pesado * $linea->factor(), 3));

        $linea->forceFill([
            'quantity' => $cantidad,
            'unit_price' => $precio,
            'weighed_at' => now(),
            'weighed_by' => $usuarioId ?: null,
        ])->save();

        $this->inventario->reservar($linea->id);
    }

    // Si el redondeo movió centavos, subtotal y pago pendiente se ponen al día antes de confirmar.
    private function cuadrarElCobro(OrdersSales $pedido): void
    {
        $subtotal = round((float) DB::table('sale_items')->where('sale_id', $pedido->id)->sum('line_total'), 2);

        if ($subtotal === round((float) $pedido->subtotal, 2)) {
            return;
        }

        // Un cobro ya hecho no se rehace: entregar exige que lo pagado sea el total.
        if (Payment::where('sale_id', $pedido->id)->where('status', 'succeeded')->exists()) {
            abort(409, 'Ese peso no cuadra con lo que ya se cobró. Pésalo otra vez.');
        }

        $pedido->forceFill(['subtotal' => $subtotal])->save();
        $pedido->refresh();
        $pago = Payment::where('sale_id', $pedido->id)->where('status', 'pending')->first();

        if ($pago !== null && (float) $pago->amount !== (float) $pedido->total) {
            $pago->forceFill(['status' => 'cancelled'])->save();
            $pago->replicate(['id', 'created_at', 'updated_at'])->forceFill([
                'status' => 'pending',
                'amount' => $pedido->total,
                'idempotency_key' => 'pedido:'.$pedido->id.':pesaje',
                'cash_tendered' => null,
            ])->save();
        }
    }
}
