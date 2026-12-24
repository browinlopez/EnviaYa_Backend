<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Equipo;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class CrearAdministradorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => ['required', Password::min(8)],
            'phone' => 'nullable|string|max:20',
            'tiendas' => 'required|array|min:1|max:50',
            'tiendas.*' => 'integer|distinct',
        ];
    }
}
