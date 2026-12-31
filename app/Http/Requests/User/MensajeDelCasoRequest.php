<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

// Lo que el vecino agrega a un caso abierto.
class MensajeDelCasoRequest extends FormRequest
{
    // El permiso lo pone la ruta (vive.aqui).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'body' => 'required|string|max:2000',
        ];
    }
}
