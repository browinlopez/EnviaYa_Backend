<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Los chats de una persona.
 */
class ChatsDeUnaPersonaRequest extends FormRequest
{
    /*
     * El permiso lo resuelve el middleware de la ruta, que es donde vive en
     * este backend. Repetirlo aqui seria una segunda fuente de verdad sobre
     * quien puede que, y la que se olvide de actualizar sera la que mande.
     */
    public function authorize(): bool
    {
        return true;
    }

    // La app no manda user_id (lo quita sinIdentidadPropia): lo tomamos del token.
    protected function prepareForValidation(): void
    {
        if (! $this->filled('user_id') && $this->user()) {
            $this->merge(['user_id' => $this->user()->user_id]);
        }
    }

    public function rules(): array
    {
        return [
            'user_id' => 'required|exists:users,id',

            /* El local que el dueno esta mirando. Sin el, salen todas,
               que es lo que hacia antes de que esto existiera. */
            'busines_id' => 'sometimes|nullable|integer|exists:businesses,id',
        ];
    }
}
