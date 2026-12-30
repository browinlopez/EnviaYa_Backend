<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

// El día del que se miran las horas libres.
class DiaDeLaZonaRequest extends FormRequest
{
    // El permiso lo pone la ruta (vive.aqui).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['dia' => 'required|date_format:Y-m-d'];
    }
}
