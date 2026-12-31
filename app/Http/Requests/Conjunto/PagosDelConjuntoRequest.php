<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Los filtros de la lista de pagos.
class PagosDelConjuntoRequest extends FormRequest
{
    // El permiso lo pone la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'estado' => ['nullable', Rule::in(ComplexPayment::ESTADOS)],
            'mes' => 'nullable|date_format:Y-m|after:2020-01|before:2100-01',
            'torre' => 'nullable|string|max:30',
            'apartamento' => 'nullable|string|max:30',
            'pagina' => 'nullable|integer|min:1',
            'por_pagina' => 'nullable|integer|min:1|max:100',
        ];
    }
}
