<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use App\Services\Inventario\KardexDelInventario;
use Illuminate\Foundation\Http\FormRequest;

// Una entrada o salida a mano, con motivo y una clave para no repetirla.
class AjusteManual extends FormRequest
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
            'products_id' => 'required|integer|min:1',
            'direccion' => 'required|in:entrada,salida',
            'cantidad' => 'required|numeric|gt:0|max:1000000',
            'motivo' => 'required|in:'.implode(',', KardexDelInventario::MOTIVOS),
            'nota' => 'nullable|string|max:300',
            'clave' => 'required|string|max:60',
        ];
    }
}
