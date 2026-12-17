<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Rechazar u ocultar sin motivo deja a quien lo revise después sin saber por qué se hizo.
class MotivoDeModeracionRequest extends FormRequest
{
    // El permiso lo pone el middleware `modulo:<módulo>,gestionar` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'motivo' => 'required|string|min:3|max:500',
        ];
    }
}
