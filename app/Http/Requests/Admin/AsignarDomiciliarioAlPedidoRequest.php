<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** La central asigna o reasigna el domiciliario de un pedido, con el tiempo estimado opcional. */
class AsignarDomiciliarioAlPedidoRequest extends FormRequest
{
    // El permiso lo resuelve el middleware de la ruta; repetirlo aquí sería una segunda fuente de verdad.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'domiciliary_id' => ['required', 'integer'],
            'minutos' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ];
    }
}
