<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Documento y cuenta de pago pueden llegar después; sin la autorización de datos no se registra.
class CrearImpulsorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|string|email|max:255',
            'data_consent' => 'accepted',
            'monthly_goal' => 'sometimes|nullable|integer|min:0|max:100000',
        ] + ReglasDelImpulsador::documentoYPago();
    }

    public function messages(): array
    {
        return ReglasDelImpulsador::mensajes();
    }
}
