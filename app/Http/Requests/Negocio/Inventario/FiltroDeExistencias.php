<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Qué parte de las existencias mirar: búsqueda, categoría y solo negativos o bajo mínimo.
class FiltroDeExistencias extends FormRequest
{
    // El negocio ya lo fijó el middleware `negocio`.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'q' => 'nullable|string|max:100',
            'categoria' => 'nullable|integer|min:1',
            'filtro' => 'nullable|in:negativos,bajo_minimo',
            'pagina' => 'nullable|integer|min:1|max:10000',
            'por_pagina' => 'nullable|integer|min:1|max:200',
        ];
    }
}
