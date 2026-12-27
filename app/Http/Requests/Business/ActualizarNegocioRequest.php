<?php

declare(strict_types=1);

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Corregir un negocio.
 */
class ActualizarNegocioRequest extends FormRequest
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
            'busines_id' => 'required|integer|exists:businesses,id',
            'name' => 'nullable|string',
            'phone' => 'nullable|string',
            'address' => 'nullable|string',
            'municipality_id' => 'nullable|integer|exists:municipalities,id',
            'NIT' => 'nullable|string',
            'razonSocial_DCD' => 'nullable|string',
            'logo' => 'nullable|string',
            'type' => 'nullable|integer|in:1,2',
            // Dar de baja una tienda o cambiar sus dueños lo decide VeciPa'Ya desde el panel.
            'state' => 'prohibited',
            'owner_ids' => 'prohibited',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'state.prohibited' => 'Activar o dar de baja la tienda lo hace VeciPa\'Ya.',
            'owner_ids.prohibited' => 'Los dueños de la tienda los cambia VeciPa\'Ya.',
        ];
    }
}
