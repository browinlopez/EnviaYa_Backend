<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Editar un impulsador: datos de contacto y si su código sigue valiendo (status 0 lo apaga).
class EditarImpulsorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'sometimes|required|string|max:255',
            'phone' => 'sometimes|nullable|string|max:30',
            'email' => 'sometimes|nullable|string|email|max:255',
            'status' => 'sometimes|boolean',
        ] + ReglasDelImpulsador::documentoYPago((int) $this->route('id'));
    }

    public function messages(): array
    {
        return ReglasDelImpulsador::mensajes();
    }
}
