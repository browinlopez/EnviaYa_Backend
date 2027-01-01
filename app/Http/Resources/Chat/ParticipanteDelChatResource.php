<?php

declare(strict_types=1);

namespace App\Http\Resources\Chat;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// Lleva los recibos de cada persona; en la lista de chats van una sola vez, en el chat.
class ParticipanteDelChatResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $participant = $this->resource;

        return [
            'user_id' => $participant->user->user_id,
            'name' => $participant->user->name,
            'role_id' => $participant->role_id,
            'joined_at' => $participant->joined_at,
            'entregado_hasta' => (int) $participant->last_delivered_message_id,
            'leido_hasta' => (int) $participant->last_read_message_id,
        ];
    }
}
