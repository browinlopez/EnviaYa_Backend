<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Equipo;

use Illuminate\Foundation\Http\FormRequest;

class ResolverEntregaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Rechazar sin decir por qué deja al administrador sin saber qué cuadrar.
            'note' => 'nullable|required_if:accion,rechazar|string|max:300',
            'accion' => 'required|in:confirmar,rechazar',
        ];
    }
}
