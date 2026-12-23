<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\MessageSent;
use App\Models\Chat\Chat;
use App\Models\Chat\Message;
use App\Models\User;
use App\Support\ResumenDeMensaje;
use Illuminate\Support\Facades\Log;

// Lo que pasa después de guardar un mensaje: el mismo camino para el que escribe y el automático.
class AnuncioDeMensaje
{
    public function anunciar(Message $message, Chat $chat, User $sender, int $destinatario): void
    {
        // Tras guardar: si Reverb falla, el mensaje ya está en la base y la app lo ve al consultar.
        try {
            broadcast(new MessageSent($message));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el mensaje de chat', [
                'message_id' => $message->message_id,
                'error' => $e->getMessage(),
            ]);
        }

        // Si escribe la tienda, el aviso lleva su nombre: el cliente le escribió a la tienda.
        $deQuien = (string) ($sender->name ?? '');
        if ($chat->busines_id && (int) $sender->rol === 2) {
            $deQuien = (string) ($chat->negocio()->value('name') ?: $deQuien);
        }

        // Push con la app cerrada; `ResumenDeMensaje` traduce las tarjetas JSON a una frase.
        Avisos::para(
            $destinatario,
            'mensaje_nuevo',
            ResumenDeMensaje::para((string) $message->content),
            [
                'chat_id' => $chat->chat_id,
                // Tocar el aviso abre ese chat: la pantalla necesita saber con quién se habla.
                'remitente_id' => $sender->user_id,
                'remitente_nombre' => $deQuien,
                // El chat abierto desde el aviso dice «Cliente», «Negocio» o «Domiciliario».
                'remitente_rol' => (int) $sender->rol,
                // Sin el negocio, una preorden abierta desde el aviso no se podía repetir.
                'business_id' => $chat->busines_id,
            ],
            titulo: $deQuien !== '' ? $deQuien : 'Mensaje nuevo',
        );
    }
}
