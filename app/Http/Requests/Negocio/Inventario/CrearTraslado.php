<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Un traslado a otra tienda del mismo dueño, con cantidades como las ve el tendero.
class CrearTraslado extends FormRequest
{
    // El negocio ya lo fijó el middleware `negocio`; el destino se revisa en el servicio.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'destino' => 'required|integer|min:1',
            'nota' => 'nullable|string|max:300',
            'clave' => 'nullable|string|max:60',
            'lineas' => 'required|array|min:1|max:200',
            'lineas.*.products_id' => 'required|integer|distinct',
            'lineas.*.cantidad' => 'required|numeric|gt:0|max:1000000',
        ];
    }
}
