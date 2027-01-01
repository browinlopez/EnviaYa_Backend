<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Operacion\Settlement;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Mover el estado de una liquidacion, o anotarle la referencia de pago.
 */
class ActualizarLiquidacionRequest extends FormRequest
{
    /*
     * El permiso lo resuelve el middleware de la ruta, que es donde vive en
     * este backend. Repetirlo aqui seria una segunda fuente de verdad sobre
     * quien puede que, y la que se olvide de actualizar sera la que mande.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'state' => 'sometimes|integer|in:'.implode(',', Settlement::ESTADOS),
            'payment_reference' => 'sometimes|nullable|string|max:100',
            'payment_channel' => 'sometimes|string|in:'.implode(',', array_keys(Settlement::CANALES_DE_GIRO)),
            'notes' => 'sometimes|nullable|string|max:500',
        ];
    }

    // Los mensajes de error dicen el campo en español y no su nombre en la base.
    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'state' => 'estado',
            'payment_reference' => 'referencia del pago',
            'payment_channel' => 'canal del giro',
            'notes' => 'notas',
        ];
    }
}
