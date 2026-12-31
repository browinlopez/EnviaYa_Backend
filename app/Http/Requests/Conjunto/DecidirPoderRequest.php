<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Aprobar un poder, o rechazarlo con motivo.
class DecidirPoderRequest extends FormRequest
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
            'aprobar' => 'required|boolean',
            'motivo' => 'required_if:aprobar,false,0|nullable|string|min:5|max:300',
        ];
    }
}
