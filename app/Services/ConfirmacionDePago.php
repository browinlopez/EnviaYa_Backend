<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use Illuminate\Support\Facades\Log;

/**
 * El momento en que un intento de compra se convierte en un pedido.
 *
 * Con pago en línea el pedido se guarda ANTES de cobrar —la pasarela necesita
 * una referencia, y si el dinero llega a moverse tiene que existir dónde
 * apuntarlo: un cobro sin registro no se puede devolver ni reconciliar—. Pero
 * hasta acá no existe para nadie: no sale en la lista de la tienda, ni en la
 * del comprador, ni en la del domiciliario, ni suena el aviso.
 *
 * Vive en un servicio y no en el controlador porque la confirmación llega por
 * DOS caminos y los dos tienen que hacer exactamente lo mismo:
 *
 *  · la respuesta de la pasarela, mientras la persona mira la pantalla;
 *  · el webhook, cuando cerró la app y el cobro se resolvió después.
 *
 * El segundo es el que importa de verdad: es el que evita que alguien pague y
 * se quede sin pedido.
 */
class ConfirmacionDePago
{
    // Lo que dice el panel de pagos del cobro que hay que devolver a mano.
    public const MARCA_SIN_CAPTURAR = 'Cobro que no se pudo capturar: devolver a mano.';

    /**
     * Da el pago por bueno y, si el pedido estaba escondido, lo saca a la luz.
     *
     * @return bool `true` si este fue el momento en que pasó a existir.
     */
    public static function confirmar(OrdersSales $order): bool
    {
        /*
         * El paso de «esperando» a «pagado» se hace en UNA sola sentencia
         * condicionada. La respuesta de la pasarela y el webhook pueden llegar
         * casi a la vez: leyendo y luego guardando, los dos veían «esperando»
         * y el pedido se anunciaba dos veces --la tienda veía 2 pedidos nuevos
         * con uno solo--. Con la condición en el UPDATE, solo uno gana.
         */
        $estabaEsperando = OrdersSales::query()
            ->whereKey($order->getKey())
            ->where('payment_state', OrdersSales::ESPERANDO_PAGO)
            ->where('state', '!=', OrdersSales::CANCELADO)
            ->update(['payment_state' => 'paid']) === 1;

        if (! $estabaEsperando && self::sinCapturar($order)) {
            return false;
        }

        $order->payment_state = 'paid';
        $order->save();

        if (! $estabaEsperando) {
            /*
             * Ya era un pedido visible —típicamente uno contra entrega, que se
             * anunció al crearse—. Volver a emitir lo pintaría dos veces en la
             * pantalla de la tienda.
             */
            return false;
        }

        /*
         * El mismo anuncio que un pedido contra entrega, por el mismo camino:
         * websocket para quien tenga la pantalla abierta y push para quien no.
         * Este es justo el caso donde el push importa mas —la confirmacion del
         * banco puede llegar minutos despues, con todo el mundo fuera de la
         * app— y donde repetir el codigo lo habria dejado sin poner.
         */
        AvisoDePedidoNuevo::anunciar($order);
        AvisoDelCobro::confirmado($order);

        return true;
    }

    // Ya soltado o cancelado: revivirlo daría un pedido sin inventario apartado; se devuelve a mano.
    private static function sinCapturar(OrdersSales $order): bool
    {
        $actual = OrdersSales::whereKey($order->getKey())->first(['payment_state', 'state']);

        if (! $actual || ! in_array($actual->payment_state, OrdersSales::SIN_PAGO, true)) {
            return false;
        }

        // El pago aprobado sobre el pedido escondido es la marca: el panel de pagos la saca de ahí.
        Log::warning(self::MARCA_SIN_CAPTURAR, [
            'order_id' => $order->orderSales_id, 'cancelado' => (int) $actual->state === OrdersSales::CANCELADO,
        ]);
        $order->payment_state = $actual->payment_state;
        $order->syncOriginalAttribute('payment_state');

        return true;
    }
}
