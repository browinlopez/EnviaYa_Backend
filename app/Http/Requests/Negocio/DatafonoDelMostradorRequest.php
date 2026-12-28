<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// Marcar o desmarcar el datáfono que se queda en el Mostrador.
class DatafonoDelMostradorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'en_mostrador' => ['required', 'boolean'],
        ];
    }
}
