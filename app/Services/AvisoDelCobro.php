<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;

// Al comprador se le dijo «te avisamos»: el banco puede resolver el cobro con la app cerrada.
class AvisoDelCobro
{
    public static function confirmado(OrdersSales $order): void
    {
        self::avisar($order, 'pago_confirmado',
            'El banco confirmó tu pago. Tu pedido #'.$order->orderSales_id.' ya está con el negocio.');
    }

    public static function rechazado(OrdersSales $order): void
    {
        self::avisar($order, 'pago_rechazado', 'El banco no aprobó el pago de tu pedido #'.$order->orderSales_id
            .'. No se hizo ningún cobro; puedes volver a pedir cuando quieras.');
    }

    private static function avisar(OrdersSales $order, string $tipo, string $mensaje): void
    {
        $comprador = $order->loadMissing('buyer')->buyer?->user_id;

        if ($comprador) {
            Avisos::para($comprador, $tipo, $mensaje, ['order_id' => $order->orderSales_id]);
        }
    }
}
