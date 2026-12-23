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
        /*
         * El mensaje sale por el websocket, además de guardarse.
         *
         * Esta línea llevaba comentada desde siempre, así que el chat no
         * era en tiempo real: la app preguntaba al servidor cada 10
         * segundos. Eso significaba hasta 10 s de retraso para ver una
         * respuesta y una petición constante por cada persona con el chat
         * abierto, cliente, tienda o domiciliario.
         *
         * Se emite dentro de la transacción a propósito NO: va después de
         * guardar, y si el envío por socket falla —Reverb caído, red
         * intermitente— el mensaje ya está en la base y la app lo verá en
         * la siguiente consulta. Perder el aviso es tolerable; perder el
         * mensaje no.
         */
        try {
            broadcast(new MessageSent($message));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el mensaje de chat', [
                'message_id' => $message->message_id,
                'error' => $e->getMessage(),
            ]);
        }

        /*
         * Y al telefono del otro, que es lo que faltaba.
         *
         * Igual que el resto del chat, esto solo salia por websocket: alguien
         * preguntaba «tiene leche deslactosada?» y si el otro lado tenia la
         * app cerrada, el mensaje esperaba a que la abriera. En un pedido en
         * curso eso es un cliente esperando una respuesta que nadie va a ver.
         *
         * EL TITULO ES EL NOMBRE DE QUIEN ESCRIBE, no «Mensaje nuevo»: en la
         * barra de notificaciones es lo unico que se lee entero, y saber
         * quien escribe es la mitad de la decision de abrir.
         *
         * Se recorta el cuerpo porque un mensaje largo se corta igual en la
         * pantalla bloqueada, y mandarlo entero solo gasta carga util.
         *
         * Y NO SE MANDA EL CONTENIDO TAL CUAL. El chat tambien lleva
         * tarjetas --el pedido que arma el tendero viaja como JSON-- y
         * copiarlas al aviso ponia esto en la campana del cliente:
         *
         *     {"type":"preorder","preorder_id":1792531797473,...
         *
         * `ResumenDeMensaje` traduce esas tarjetas a una frase y deja el
         * texto normal como estaba.
         */
        /*
         * Si escribe LA TIENDA, el aviso dice el nombre de la tienda. El
         * cliente le escribió a «Tienda de prueba», no a la persona que la
         * atiende: ver «Geovanny Boom» en la campana no le dice nada.
         */
        $deQuien = (string) ($sender->name ?? '');
        if ($chat->busines_id && (int) $sender->rol === 2) {
            $deQuien = (string) ($chat->negocio()->value('name') ?: $deQuien);
        }

        Avisos::para(
            $destinatario,
            'mensaje_nuevo',
            ResumenDeMensaje::para((string) $message->content),
            [
                'chat_id' => $chat->chat_id,
                // Para que tocar el aviso abra ESE chat: la pantalla necesita
                // saber con quien se habla, no solo el numero del chat.
                'remitente_id' => $sender->user_id,
                'remitente_nombre' => $deQuien,
                // Con quién se habla: el chat abierto desde el aviso dice
                // «Cliente», «Negocio» o «Domiciliario» bajo el nombre.
                'remitente_rol' => (int) $sender->rol,
                // De qué negocio es el chat: abierto desde el aviso, una
                // pre-orden vieja sin negocio no se podía repetir.
                'business_id' => $chat->busines_id,
            ],
            titulo: $deQuien !== '' ? $deQuien : 'Mensaje nuevo',
        );
    }
}
