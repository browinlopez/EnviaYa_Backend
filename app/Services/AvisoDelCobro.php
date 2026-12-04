<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;

// Al comprador se le dijo «te avisamos»: el banco puede resolver el cobro con la app cerrada.
class AvisoDelCobro
{
    public static function confirmado(OrdersSales $venta): void
    {
        self::avisar($venta, 'pago_confirmado',
            'El banco confirmó tu pago. Tu pedido #'.$venta->id.' ya está con el negocio.');
    }

    public static function rechazado(OrdersSales $venta): void
    {
        self::avisar($venta, 'pago_rechazado', 'El banco no aprobó el pago de tu pedido #'.$venta->id
            .'. No se hizo ningún cobro; puedes volver a pedir cuando quieras.');
    }

    private static function avisar(OrdersSales $venta, string $tipo, string $mensaje): void
    {
        $comprador = $venta->channel === 'pos' ? null : $venta->loadMissing('buyer')->buyer?->user_id;

        if ($comprador) {
            Avisos::para($comprador, $tipo, $mensaje, ['order_id' => $venta->id]);
        }
    }
}
