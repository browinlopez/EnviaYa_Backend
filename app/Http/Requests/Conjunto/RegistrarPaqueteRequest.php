<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Lo que el celador anota al recibir: el apartamento manda, lo demás es opcional.
class RegistrarPaqueteRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno o el turno del celador).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tower' => 'required|string|max:30',
            'apartment' => 'required|string|max:30',
            'carrier' => 'nullable|string|max:60',
            'description' => 'nullable|string|max:200',
            'photo' => 'nullable|image|max:4096',
        ];
    }
}
