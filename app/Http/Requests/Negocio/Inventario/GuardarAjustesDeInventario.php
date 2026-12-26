<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Los interruptores de la tienda; la lista de espera llega con la app de enero.
class GuardarAjustesDeInventario extends FormRequest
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
            'low_stock_alerts' => 'sometimes|boolean',
            'expiry_alerts' => 'sometimes|boolean',
            'expiry_days' => 'sometimes|integer|min:1|max:365',
            'default_min_stock' => 'sometimes|integer|min:0|max:100000',
            'waitlist' => 'sometimes|boolean|declined',
            // Con inventario, el cliente no puede pedir lo agotado: ver `VentaConInventario`.
            'vende_con_inventario' => 'sometimes|boolean',
        ];
    }
}
