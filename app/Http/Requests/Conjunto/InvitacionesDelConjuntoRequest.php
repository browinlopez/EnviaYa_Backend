<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\InvitacionDeVisita;
use Illuminate\Foundation\Http\FormRequest;

class InvitacionesDelConjuntoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d',
            // Por el día de la visita o por el día en que se hizo la invitación.
            'fecha' => 'nullable|string|in:visita,creada',
            'torre' => 'nullable|string|max:30',
            'apartamento' => 'nullable|string|max:30',
            'estado' => 'nullable|string|in:'.implode(',', [
                InvitacionDeVisita::VIGENTE, InvitacionDeVisita::PASADA, InvitacionDeVisita::ANULADA,
            ]),
            'busca' => 'nullable|string|max:120',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ];
    }
}
