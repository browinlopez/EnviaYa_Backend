<?php

declare(strict_types=1);

namespace App\Http\Resources\Chat;

use App\Models\Chat\Chat;
use App\Models\Chat\ChatParticipant;
use App\Models\Chat\Message;
use App\Models\User;
use App\Support\AvisoDelSistema;
use App\Support\CobroDeLaTarjeta;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * UNA CONVERSACION EN LA LISTA DE CHATS. Siete claves.
 *
 * Era el cierre `->map()` de `ChatController::getUserChats()`.
 *
 * NO ES `ChatResource`, que es la conversacion ABIERTA. La diferencia es de
 * proposito y se ve en las claves: esta lleva el ultimo mensaje aplastado en
 * tres campos --`last_message`, `last_message_at`, `last_message_user_id`--
 * para pintar la vista previa de la lista, y NO lleva `messages`, que seria
 * traerse el historial completo de cada conversacion para dibujar una lista.
 */
class ChatDeLaListaResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /* Tipado a proposito: sin esto el recurso es `mixed` y los avisos
           de relacion no declarada no se arreglan, se esconden. */
        /** @var Chat $chat */
        $chat = $this->resource;
        $ultimo = $chat->messages->first();
        $otros = $chat->participants->where('user_id', '!=', (int) $request->user()?->getKey());

        return [
            'chat_id' => $chat->chat_id,
            'type' => $chat->type,
            /*
             * El NOMBRE DEL NEGOCIO, si es un chat con una tienda: el comprador
             * reconoce «Tienda Lupe», no el nombre de quien la atiende.
             */
            'negocio' => $chat->negocio?->name,
            'business_id' => $chat->busines_id,
            'created_at' => $chat->created_at,
            // La vista previa dice el aviso de anulación como lo lee quien mira la lista.
            'last_message' => CobroDeLaTarjeta::contenido(
                AvisoDelSistema::paraQuienLee($ultimo?->content, (int) $chat->chat_id, $request->user()?->getKey())),
            'last_message_at' => $ultimo?->created_at,
            'last_message_user_id' => $ultimo?->user_id,
            'last_message_id' => $ultimo?->message_id,
            // Hasta dónde le llegó y leyó la otra persona: con eso se pintan los chulitos.
            'entregado_hasta' => (int) $otros->min('last_delivered_message_id'),
            'leido_hasta' => (int) $otros->min('last_read_message_id'),
            'participants' => ParticipanteDeLaListaResource::collection($chat->participants)->resolve(),
            'contacto' => self::contacto($chat, $otros, (int) $request->user()?->getKey()),
        ];
    }

    // Con quién se habla aunque ya no figure entre los participantes: antes salía «Desconocido».
    /**
     * @param  iterable<ChatParticipant>  $otros
     * @return array{user_id: int, name: string|null, role_id: int|null}|null
     */
    private static function contacto(Chat $chat, iterable $otros, int $yo): ?array
    {
        foreach ($otros as $p) {
            if ($p->user !== null) {
                return ['user_id' => (int) $p->user->user_id, 'name' => $p->user->name, 'role_id' => $p->role_id];
            }
        }

        // Solo cuando falta: el último que escribió y no soy yo.
        $suyo = Message::where('chat_id', $chat->chat_id)->where('user_id', '!=', $yo)
            ->orderByDesc('id')->first(['user_id', 'role_id']);
        $quien = $suyo === null ? null : User::find($suyo->user_id);

        return $quien === null ? null
            : ['user_id' => (int) $quien->user_id, 'name' => $quien->name, 'role_id' => $suyo->role_id];
    }
}
