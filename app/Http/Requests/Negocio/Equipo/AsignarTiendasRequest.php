<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Equipo;

use Illuminate\Foundation\Http\FormRequest;

class AsignarTiendasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Vacío desactiva al administrador en todas las tiendas del dueño.
            'tiendas' => 'present|array|max:50',
            'tiendas.*' => 'integer|distinct',
        ];
    }
}
