<?php

declare(strict_types=1);

namespace App\Http\Requests\Operacion;

use Illuminate\Foundation\Http\FormRequest;

/**
 * El equipo registra un pago/consignación de un domiciliario desde el panel.
 *
 * A diferencia de `declararDeposito` (que lo hace el domiciliario desde su app y
 * nace pendiente), este lo registra alguien del equipo que ya recibió la plata,
 * así que se crea y se confirma de una. El permiso lo resuelve el middleware de
 * la ruta, que es donde vive en este backend.
 */
class RegistrarDepositoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'domiciliary_id' => 'required|integer|exists:couriers,id',
            'amount' => 'required|numeric|min:1',
            'reference' => 'nullable|string|max:100',
            'deposited_at' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ];
    }
}
