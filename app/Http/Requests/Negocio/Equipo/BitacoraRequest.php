<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Equipo;

use Illuminate\Foundation\Http\FormRequest;

class BitacoraRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'user_id' => 'nullable|integer',
            'pagina' => 'nullable|integer|min:1|max:200',
            'por_pagina' => 'nullable|integer|min:5|max:100',
            // Días completos en hora de Colombia; con uno solo, el otro queda abierto.
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d|after_or_equal:desde',
        ];
    }
}
