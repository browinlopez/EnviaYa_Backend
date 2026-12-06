<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Order\OrdersSales;

// La tarjeta queda «paid» al hacer el pedido; si el dinero ya entró lo dice el pago, no la tarjeta.
final class CobroDeLaTarjeta
{
    public static function contenido(mixed $contenido): mixed
    {
        if (! is_string($contenido) || ! str_contains($contenido, '"order_id"')) {
            return $contenido;
        }

        $tarjeta = json_decode($contenido, true);
        if (! is_array($tarjeta) || ($tarjeta['type'] ?? null) !== 'preorder' || empty($tarjeta['order_id'])) {
            return $contenido;
        }

        $tarjeta['cobrado'] = OrdersSales::find((int) $tarjeta['order_id'])?->payment_state === 'paid';

        return (string) json_encode($tarjeta, JSON_UNESCAPED_UNICODE);
    }
}
