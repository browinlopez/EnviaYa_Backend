<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// El Excel de coeficientes.
class SubirCoeficientesRequest extends FormRequest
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
            'archivo' => 'required|file|extensions:xlsx,xls,csv|max:5120',
        ];
    }
}
