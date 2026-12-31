<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexScheduledNotice;
use App\Services\Conjuntos\CarteleraDelConjunto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AvisoProgramadoRequest extends FormRequest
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
            'title' => 'required|string|max:120',
            'body' => 'required|string|max:2000',
            'audience' => ['sometimes', Rule::in(CarteleraDelConjunto::AUDIENCIAS)],
            'tower' => 'nullable|string|max:30',
            'is_important' => 'sometimes|boolean',
            'frequency' => ['required', Rule::in(ComplexScheduledNotice::FRECUENCIAS)],
            'date' => 'required|date_format:Y-m-d',
            'time' => 'required|date_format:H:i',
            'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:date',
            'lasts_days' => 'nullable|integer|between:1,365',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['ends_on.after_or_equal' => 'La fecha de fin no puede ser antes de la primera vez.'];
    }
}
