<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

// El apartamento y la hora de salida no se piden: salen de la residencia y de la zona.
class PedirZonaRequest extends FormRequest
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
            'area_id' => 'required|integer',
            'starts_at' => 'required|date',
            'note' => 'nullable|string|max:200',
        ];
    }
}
