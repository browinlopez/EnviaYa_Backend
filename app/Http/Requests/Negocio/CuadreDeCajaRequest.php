<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

/** El conteo de la caja de hoy: cuánto efectivo hay y, si no cuadra, por qué. */
class CuadreDeCajaRequest extends FormRequest
{
    /** La puerta la cuida la ruta (sesión y pertenencia al negocio). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'contado' => 'required|numeric|min:0|max:999999999',
            'nota' => 'nullable|string|max:300',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'contado.required' => 'Escribe cuánto efectivo tienes en la caja.',
            'contado.min' => 'Lo contado no puede ser negativo.',
            'nota.max' => 'La nota es muy larga: máximo 300 letras.',
        ];
    }
}
