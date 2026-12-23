<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Cambiar una compra que aún no llega; lo que no viene se deja como estaba.
class EditarCompra extends FormRequest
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
            'supplier_id' => 'sometimes|integer',
            'notes' => 'sometimes|nullable|string|max:300',
            'forma_de_pago' => 'sometimes|nullable|in:efectivo,transferencia,credito',
            'lineas' => 'sometimes|array|min:1|max:200',
            'lineas.*.products_id' => 'required|integer|distinct',
            'lineas.*.cantidad' => 'required|numeric|gt:0|max:1000000',
            'lineas.*.precio' => 'required|numeric|min:0|max:100000000',
        ];
    }
}
