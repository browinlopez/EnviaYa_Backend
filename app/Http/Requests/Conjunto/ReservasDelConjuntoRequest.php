<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// El rango de reservas que se mira; sin fechas, de hoy a dos semanas.
class ReservasDelConjuntoRequest extends FormRequest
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
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde',
            'area_id' => 'nullable|integer',
            'estado' => 'nullable|in:pendiente',
        ];
    }
}
