<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Filtros de las vistas de inventario y caja de las tiendas en el panel; todo es consulta.
class SupervisionDeTiendasRequest extends FormRequest
{
    // El permiso lo pone el middleware `modulo:negocios` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'business_id' => ['nullable', 'integer', 'min:1'],
            'estado' => ['nullable', 'in:enviado,recibido,cancelado'],
            'abiertas' => ['nullable', 'boolean'],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:100'],
            'filtro' => ['nullable', 'in:negativos,bajo_minimo'],
            'tipo' => ['nullable', 'string', 'max:30'],
            'producto' => ['nullable', 'integer', 'min:1'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'pagina' => ['nullable', 'integer', 'min:1'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}
