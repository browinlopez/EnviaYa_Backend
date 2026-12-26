<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// Un datáfono de los que Bold tiene enlazados a la llave; el modelo y el nombre salen de Bold.
class GuardarDatafonoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'serial' => 'required|string|max:60',
            'name' => 'nullable|string|max:120',
        ];
    }
}
