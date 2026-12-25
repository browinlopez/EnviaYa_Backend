<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Quitar el segundo factor de otro abre su cuenta: se dice por qué, y queda en Auditoría.
class QuitarSegundoFactorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['motivo' => 'required|string|min:5|max:500'];
    }

    public function messages(): array
    {
        return ['motivo.required' => 'Escribe por qué: por ejemplo, «perdió el teléfono».'];
    }
}
