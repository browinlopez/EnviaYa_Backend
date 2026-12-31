<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

// A quién le da el poder. Con su correo podrá votar desde la app.
class DarPoderRequest extends FormRequest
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
            'name' => 'required|string|min:3|max:120',
            'document' => ['required', 'string', 'max:20', 'regex:/^(?:\D*\d){5,15}\D*$/'],
            'email' => 'nullable|email|max:150',
        ];
    }
}
