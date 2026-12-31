<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexCensus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CensoDelConjuntoRequest extends FormRequest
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
            'estado' => ['nullable', Rule::in([ComplexCensus::POR_REVISAR, ComplexCensus::REVISADO, ComplexCensus::POR_CORREGIR])],
            'tenencia' => ['nullable', Rule::in([ComplexCensus::PROPIETARIO, ComplexCensus::ARRENDATARIO])],
            'pasados' => 'nullable|boolean',
            'torre' => 'nullable|string|max:30',
            'apartamento' => 'nullable|string|max:30',
            'placa' => 'nullable|string|max:12',
            'pagina' => 'nullable|integer|min:1',
            'por_pagina' => 'nullable|integer|min:5|max:100',
        ];
    }
}
