<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Buscar entre los apartamentos o sus coeficientes.
class ApartamentosDeLaAsambleaRequest extends FormRequest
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
            'torre' => 'sometimes|nullable|string|max:30',
            'apartamento' => 'sometimes|nullable|string|max:30',
            'presentes' => 'sometimes|boolean',
            'pagina' => 'sometimes|integer|min:1',
            'por_pagina' => 'sometimes|integer|min:10|max:100',
        ];
    }
}
