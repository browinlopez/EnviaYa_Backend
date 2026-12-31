<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Empezar un corte a mano; nunca con fecha futura.
class CorteDeCarteraRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'corte' => 'required|'.'date_format:Y-m-d|after:2020-01-01|before_or_equal:'.now('America/Bogota')->toDateString(),
            'copiar' => 'sometimes|boolean',
        ];
    }
}
