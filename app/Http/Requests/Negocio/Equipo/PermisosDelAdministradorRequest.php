<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Equipo;

use App\Services\Negocios\PermisosDelAdministrador;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PermisosDelAdministradorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Vacío lo deja entrar solo a lo que es de todos: su cuenta, el horario y la pausa.
            'permisos' => 'present|array|max:'.count(PermisosDelAdministrador::CLAVES),
            'permisos.*' => ['string', 'distinct', Rule::in(PermisosDelAdministrador::CLAVES)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'permisos.present' => 'Elige qué partes de la tienda puede ver.',
            'permisos.*.in' => 'Esa opción no existe en el menú de la tienda.',
        ];
    }
}
