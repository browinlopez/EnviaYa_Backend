<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// El mínimo propio de un producto; vacío vuelve al general de la tienda.
class MinimoDelProducto extends FormRequest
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
            'min_stock' => 'present|nullable|numeric|min:0|max:100000',
        ];
    }
}
