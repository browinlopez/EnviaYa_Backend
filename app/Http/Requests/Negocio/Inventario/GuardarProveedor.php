<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Un proveedor de la tienda; de barrio, así que solo el nombre es obligatorio.
class GuardarProveedor extends FormRequest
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
            'name' => 'required|string|max:120',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:120',
            'address' => 'nullable|string|max:200',
            'notes' => 'nullable|string|max:300',
        ];
    }
}
