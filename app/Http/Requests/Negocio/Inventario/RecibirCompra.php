<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Lo que llegó; la referencia evita sumar dos veces la misma entrega.
class RecibirCompra extends FormRequest
{
    // El negocio ya lo fijó el middleware `negocio`.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'referencia' => 'required|string|max:60',
            'lineas' => 'required|array|min:1|max:200',
            'lineas.*.id' => 'required|integer',
            'lineas.*.cantidad' => 'required|numeric|min:0|max:1000000',
            'actualizar_costo' => 'sometimes|array|max:200',
            'actualizar_costo.*' => 'integer',
        ];
    }
}
