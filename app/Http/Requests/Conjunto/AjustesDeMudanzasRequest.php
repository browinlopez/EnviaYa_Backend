<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Qué días y a qué horas se puede mudar la gente. Los días van de 1 (lunes) a 7.
class AjustesDeMudanzasRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'weekdays' => 'required|array|min:1',
            'weekdays.*' => 'integer|between:1,7',
            'opens_at' => 'required|date_format:H:i',
            'closes_at' => 'required|date_format:H:i|after:opens_at',
            'slot_minutes' => 'required|integer|min:30|max:720',
            'max_at_once' => 'sometimes|integer|between:1,10',
            'max_per_unit' => 'sometimes|integer|between:1,10',
            'requires_approval' => 'required|boolean',
            'rules' => 'nullable|string|max:1000',
        ];
    }
}
