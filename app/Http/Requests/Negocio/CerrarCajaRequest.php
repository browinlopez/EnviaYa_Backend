<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// El arqueo del dueño (ADR-009 §3): cuánto contó y, si quiere, por qué no cuadra.
class CerrarCajaRequest extends FormRequest
{
    // La tienda sale de la sesión (middleware del grupo `negocio`), nunca del cuerpo.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'contado' => 'required|numeric|min:0|max:9999999999',
            'notas' => 'sometimes|nullable|string|max:500',
        ];
    }
}
