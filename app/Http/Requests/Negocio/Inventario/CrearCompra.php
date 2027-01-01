<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Una compra con cantidades como las ve el tendero; «llegó mercancía» la trae ya recibida.
class CrearCompra extends FormRequest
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
            'supplier_id' => 'nullable|integer',
            'borrador' => 'sometimes|boolean',
            'recibida' => 'sometimes|boolean',
            'referencia' => 'required_if_accepted:recibida|string|max:60',
            'actualizar_costo' => 'sometimes|array|max:200',
            'actualizar_costo.*' => 'integer',
            'notes' => 'nullable|string|max:300',
            'forma_de_pago' => 'nullable|in:efectivo,transferencia,credito',
            'lineas' => 'required|array|min:1|max:200',
            'lineas.*.products_id' => 'required|integer|distinct',
            'lineas.*.cantidad' => 'required|numeric|gt:0|max:1000000',
            'lineas.*.precio' => 'required|numeric|min:0|max:100000000',
        ];
    }
}
