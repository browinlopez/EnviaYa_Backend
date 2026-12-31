<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Los filtros de la cartera.
class CarteraDelConjuntoRequest extends FormRequest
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
            'corte' => 'nullable|integer|min:1',
            'torre' => 'nullable|string|max:30',
            'apartamento' => 'nullable|string|max:30',
            'saldo' => 'nullable|in:con,sin',
            'pagina' => 'nullable|integer|min:1',
            'por_pagina' => 'nullable|integer|min:1|max:100',
        ];
    }
}
