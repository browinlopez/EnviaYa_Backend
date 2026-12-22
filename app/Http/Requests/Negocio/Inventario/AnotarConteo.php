<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Lo contado de un producto; volver a contarlo reemplaza lo anterior.
class AnotarConteo extends FormRequest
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
            'products_id' => 'required|integer',
            'contado' => 'required|numeric|min:0|max:1000000',
            'nota' => 'nullable|string|max:200',
        ];
    }
}
