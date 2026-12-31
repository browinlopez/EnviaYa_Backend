<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Cerrar, reabrir o descargar un mes.
class MesContableRequest extends FormRequest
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
            'mes' => 'required|date_format:Y-m|after:2020-01|before:2100-01',
            'formato' => 'nullable|in:pdf,xlsx',
        ];
    }
}
