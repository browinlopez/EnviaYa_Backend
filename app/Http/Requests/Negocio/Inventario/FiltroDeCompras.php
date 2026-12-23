<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// El estado por el que se filtran las compras.
class FiltroDeCompras extends FormRequest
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
            'status' => 'nullable|in:borrador,pedido,parcial,recibido,cancelado',
        ];
    }
}
