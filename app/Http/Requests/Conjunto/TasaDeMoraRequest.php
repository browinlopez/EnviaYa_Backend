<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// La tasa de un mes, en porcentaje mensual.
class TasaDeMoraRequest extends FormRequest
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
            'period' => 'required|date_format:Y-m',
            'rate' => 'required|numeric|gt:0|max:5',
        ];
    }
}
