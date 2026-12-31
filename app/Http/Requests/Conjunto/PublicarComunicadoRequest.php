<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Services\Conjuntos\CarteleraDelConjunto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Un comunicado de la cartelera: corto, para que se lea en la notificación.
class PublicarComunicadoRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno o el turno del celador).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => 'required|string|max:120',
            'body' => 'required|string|max:2000',
            'tower' => 'nullable|string|max:30',
            'audience' => ['sometimes', Rule::in(CarteleraDelConjunto::AUDIENCIAS)],
            'is_important' => 'sometimes|boolean',
            'ends_at' => 'nullable|date|after:now',
        ];
    }
}
