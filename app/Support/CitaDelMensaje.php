<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Chat\Message;
use App\Services\PreordenDelChat;

// El mensaje al que se responde, resumido: una tarjeta citada se lee como frase.
final class CitaDelMensaje
{
    /** @return array{message_id: int, user_id: int, name: string|null, texto: string}|null */
    public static function de(Message $mensaje): ?array
    {
        $citado = $mensaje->reply_to_message_id === null ? null : $mensaje->citado;

        return $citado === null ? null : [
            'message_id' => $citado->message_id,
            'user_id' => $citado->user_id,
            'name' => $citado->user?->name,
            'texto' => self::texto($citado->content),
        ];
    }

    private static function texto(string $contenido): string
    {
        $tarjeta = PreordenDelChat::tarjeta($contenido);
        if ($tarjeta === null) {
            return ResumenDeMensaje::para($contenido);
        }

        // La cita la leen los dos: «te pidió» sonaría mal para quien hizo el pedido.
        $items = is_array($tarjeta['items'] ?? null) ? $tarjeta['items'] : [];
        $total = (float) ($tarjeta['total'] ?? PreordenDelChat::total($items));

        return 'Pedido: '.count($items).(count($items) === 1 ? ' producto' : ' productos').' · $'.number_format($total, 0, ',', '.');
    }
}
