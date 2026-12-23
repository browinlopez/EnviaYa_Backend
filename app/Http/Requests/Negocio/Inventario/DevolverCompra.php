<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Lo que se le regresa al proveedor; la clave evita descontarlo dos veces.
class DevolverCompra extends FormRequest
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
            'clave' => 'required|string|max:60',
            'nota' => 'nullable|string|max:300',
            'lineas' => 'required|array|min:1|max:200',
            'lineas.*.id' => 'required|integer',
            'lineas.*.cantidad' => 'required|numeric|min:0|max:1000000',
        ];
    }
}
