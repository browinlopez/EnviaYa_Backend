<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Una compra a un proveedor, con cantidades como las ve el tendero.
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
            'supplier_id' => 'required|integer',
            'borrador' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:300',
            'forma_de_pago' => 'nullable|in:efectivo,transferencia,credito',
            'lineas' => 'required|array|min:1|max:200',
            'lineas.*.products_id' => 'required|integer|distinct',
            'lineas.*.cantidad' => 'required|numeric|gt:0|max:1000000',
            'lineas.*.precio' => 'required|numeric|min:0|max:100000000',
        ];
    }
}
