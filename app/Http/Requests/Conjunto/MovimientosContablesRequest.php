<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexLedgerCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Los filtros de la lista de movimientos.
class MovimientosContablesRequest extends FormRequest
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
            'mes' => 'nullable|date_format:Y-m|after:2020-01|before:2100-01',
            'tipo' => ['nullable', Rule::in(ComplexLedgerCategory::TIPOS)],
            'categoria' => 'nullable|integer',
            'pagina' => 'nullable|integer|min:1',
            'por_pagina' => 'nullable|integer|min:1|max:100',
        ];
    }
}
