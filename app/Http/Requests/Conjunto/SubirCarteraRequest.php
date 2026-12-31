<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// El Excel de cartera con su fecha de corte; nunca una fecha futura.
class SubirCarteraRequest extends FormRequest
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
            'archivo' => 'required|file|extensions:xlsx,xls,csv|max:5120',
            'corte' => 'required|date_format:Y-m-d|after:2020-01-01|before_or_equal:'.now('America/Bogota')->toDateString(),
        ];
    }
}
