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
        ];
    }
}
