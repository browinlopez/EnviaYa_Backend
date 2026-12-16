<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Order\OrdersSales;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** La central mueve un pedido a preparando, entregado o cancelado. */
class MoverEstadoDelPedidoRequest extends FormRequest
{
    // El permiso lo resuelve el middleware de la ruta; repetirlo aquí sería una segunda fuente de verdad.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'state' => ['required', 'integer', Rule::in([OrdersSales::PREPARANDO, OrdersSales::ENTREGADO, OrdersSales::CANCELADO])],
            'motivo' => ['nullable', 'string', 'max:500'],
            'paga_con' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
