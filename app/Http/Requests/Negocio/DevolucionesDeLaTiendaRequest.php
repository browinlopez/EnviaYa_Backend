<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// El listado de devoluciones de la tienda: `pendientes=1` deja solo las que tiene por transferir.
class DevolucionesDeLaTiendaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'pendientes' => 'nullable|boolean',
            'pagina' => 'nullable|integer|min:1|max:10000',
            'por_pagina' => 'nullable|integer|min:1|max:100',
        ];
    }
}
