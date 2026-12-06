<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Devolver o asignar un cobro sin pedido: la nota es opcional y `order_id` solo sirve para asignar.
class ResolverCobroSinPedidoRequest extends FormRequest
{
    // El permiso lo pone el middleware `modulo:pagos,gestionar` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'nota' => 'nullable|string|max:500',
            'order_id' => 'nullable|integer|min:1',
        ];
    }
}
