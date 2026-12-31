<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Una zona común y sus reglas de reserva.
class GuardarZonaRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno o el turno del celador).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:60',
            'capacity' => 'nullable|integer|min:1|max:5000',
            'opens_at' => 'required|date_format:H:i',
            'closes_at' => 'required|date_format:H:i|after:opens_at',
            'weekdays' => 'sometimes|array|min:1',
            'weekdays.*' => 'integer|between:1,7',
            'slot_minutes' => 'required|integer|min:15|max:720',
            'rules' => 'nullable|string|max:1000',
            'is_active' => 'sometimes|boolean',
            // Con aprobación, lo que pide el vecino espera la respuesta de la administración.
            'requires_approval' => 'sometimes|boolean',
        ];
    }
}
