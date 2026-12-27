<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

/** Cerrar el día: con conteo nuevo, o con el último que ya se hizo hoy. */
class CerrarElDiaRequest extends FormRequest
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
            'contado' => 'nullable|numeric|min:0|max:999999999',
            'nota' => 'nullable|string|max:300',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'contado.min' => 'Lo contado no puede ser negativo.',
            'nota.max' => 'La nota es muy larga: máximo 300 letras.',
        ];
    }
}
