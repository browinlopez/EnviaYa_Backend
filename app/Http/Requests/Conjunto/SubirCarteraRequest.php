<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// El Excel con la fecha de un corte nuevo, o para agregarlo al vigente.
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
            'agregar' => 'sometimes|boolean',
            'corte' => 'required_unless:agregar,1,true|nullable|date_format:Y-m-d|after:2020-01-01|before_or_equal:'.now('America/Bogota')->toDateString(),
        ];
    }
}
