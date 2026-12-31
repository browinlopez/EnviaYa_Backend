<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Si los vecinos ven el resumen de los meses cerrados.
class QuienVeLasCuentasRequest extends FormRequest
{
    // El permiso lo pone la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['los_vecinos_lo_ven' => 'required|boolean'];
    }
}
