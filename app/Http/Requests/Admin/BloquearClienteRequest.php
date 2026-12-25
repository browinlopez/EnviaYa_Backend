<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Bloquear o desbloquear exige el motivo: es lo que se le explica al cliente cuando pregunte.
class BloquearClienteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bloquear' => 'required|boolean',
            'motivo' => 'required|string|min:5|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Escribe el motivo: queda en Auditoría con tu nombre.',
            'motivo.min' => 'El motivo es muy corto: di qué pasó.',
        ];
    }
}
