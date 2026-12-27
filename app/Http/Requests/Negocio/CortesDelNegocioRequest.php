<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

class CortesDelNegocioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d|after_or_equal:desde',
            'pagina' => 'nullable|integer|min:1',
            'por_pagina' => 'nullable|integer|min:1|max:50',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'desde.date_format' => 'La fecha «desde» va como AAAA-MM-DD.',
            'hasta.date_format' => 'La fecha «hasta» va como AAAA-MM-DD.',
            'hasta.after_or_equal' => 'La fecha «hasta» no puede ser anterior a «desde».',
        ];
    }
}
