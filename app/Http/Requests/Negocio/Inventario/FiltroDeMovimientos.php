<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// El kardex de la tienda o de un producto, entre dos fechas y de un tipo.
class FiltroDeMovimientos extends FormRequest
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
            'producto' => 'nullable|integer|min:1',
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d|after_or_equal:desde',
            'tipo' => 'nullable|in:opening,purchase,return_in,adjustment_in,sale,return_out,adjustment_out,waste',
            'pagina' => 'nullable|integer|min:1|max:10000',
            'por_pagina' => 'nullable|integer|min:1|max:200',
        ];
    }
}
