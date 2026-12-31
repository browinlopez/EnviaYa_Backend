<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// El coeficiente de un apartamento, en porcentaje.
class CoeficienteRequest extends FormRequest
{
    // El permiso lo pone la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tower' => 'required|string|max:30',
            'apartment' => 'required|string|max:30',
            'coefficient' => 'required|numeric|gt:0|max:100',
        ];
    }
}
