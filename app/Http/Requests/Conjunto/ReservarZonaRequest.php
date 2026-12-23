<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// La reserva la hace la administración a nombre del apartamento.
class ReservarZonaRequest extends FormRequest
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
            'area_id' => 'required|integer',
            'tower' => 'required|string|max:30',
            'apartment' => 'required|string|max:30',
            'starts_at' => 'required|date|after:now',
            'ends_at' => 'required|date|after:starts_at',
            'note' => 'nullable|string|max:200',
        ];
    }
}
