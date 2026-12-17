<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Varios apartamentos de una vez: el panel expande los rangos («101-110») y manda la lista. */
class AgregarUnidadesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'codes' => ['required', 'array', 'min:1', 'max:500'],
            'codes.*' => ['required', 'string', 'max:40'],
        ];
    }
}
