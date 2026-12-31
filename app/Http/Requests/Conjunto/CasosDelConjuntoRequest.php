<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexCase;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Los filtros de la bandeja de PQRS del conjunto.
class CasosDelConjuntoRequest extends FormRequest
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
            'estado' => ['nullable', Rule::in(ComplexCase::ESTADOS)],
            'tipo' => ['nullable', Rule::in(ComplexCase::TIPOS)],
            'torre' => 'nullable|string|max:30',
            'apartamento' => 'nullable|string|max:30',
            'busca' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ];
    }
}
