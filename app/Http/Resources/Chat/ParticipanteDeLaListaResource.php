<?php

declare(strict_types=1);

namespace App\Http\Resources\Chat;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// Sin correo, teléfono ni dirección: la lista la lee cualquiera con quien se habló.
class ParticipanteDeLaListaResource extends JsonResource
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
        ];
    }
}
