<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Http\Controllers\Controller;
use App\Models\Buyer\Buyer;
use App\Models\Order\OrdersSales;
use App\Services\PinDeEntrega;
use Illuminate\Http\Request;

/**
 * QUIÉN VE EL PIN, Y LA DEVOLUCIÓN.
 *
 * El PIN está oculto en el modelo (`OrdersSales::$hidden`): no sale en ningún
 * JSON de pedido, porque el domiciliario los recibe todos. Lo pueden ver:
 *
 *  · el comprador, que es quien se lo dice al domiciliario;
 *  · el negocio, para dárselo al domiciliario si el cliente no lo encuentra
 *    o si se agotaron los intentos.
 */
class PinDeEntregaController extends Controller
{
    public function delComprador(Request $request, int $id)
    {
        $comprador = Buyer::where('user_id', $request->user()->user_id)->first();
        $pedido = OrdersSales::sinBorrador()->find($id);

        if (! $comprador || ! $pedido || (int) $pedido->buyer_id !== (int) $comprador->buyer_id) {
            return response()->json(['message' => 'Ese pedido no es tuyo.'], 404);
        }

        return response()->json(['data' => $this->datos($pedido, paraElCliente: true)]);
    }

    public function delNegocio(Request $request, int $id)
    {
        $pedido = $this->delMio($request, $id);

        if (! $pedido) {
            return response()->json(['message' => 'Ese pedido no es de tu negocio.'], 404);
        }

        return response()->json(['data' => $this->datos($pedido)]);
    }

    private function delMio(Request $request, int $id): ?OrdersSales
    {
        $negocio = (int) $request->attributes->get('busines_id');

        return OrdersSales::whereKey($id)->where('business_id', $negocio)->sinBorrador()->first();
    }

    private function datos(OrdersSales $pedido, bool $paraElCliente = false): array
    {
        $enCamino = $pedido->state === OrdersSales::EN_CAMINO;

        /*
         * EL CÓDIGO PARA RECOGER SOLO LO VE EL CLIENTE. Si la tienda lo
         * viera, pedirlo en el mostrador no probaría nada.
         */
        $porRecoger = $pedido->pickup
            && in_array($pedido->state, [OrdersSales::NUEVO, OrdersSales::PREPARANDO], true);
        $paraRecoger = $paraElCliente && $porRecoger;

        return [
            'pin' => ($enCamino || $paraRecoger) ? $pedido->pin_entrega : null,
            'para_recoger' => $paraRecoger,
            // El mostrador también se bloquea: la tienda ve aquí que solo le queda cancelar.
            'bloqueado' => ($enCamino || $porRecoger) && $pedido->pin_intentos >= PinDeEntrega::INTENTOS,
            'llego_at' => $pedido->llego_at,
        ];
    }
}
