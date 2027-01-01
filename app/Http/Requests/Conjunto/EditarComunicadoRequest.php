<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Lo mismo que se escribe al publicar, menos la torre y el público: a quién llegó no cambia.
class EditarComunicadoRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno en Aliados, modulo:conjuntos en el panel).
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
            'is_important' => 'sometimes|boolean',
            'ends_at' => 'sometimes|nullable|date|after:now',
        ];
    }
}
