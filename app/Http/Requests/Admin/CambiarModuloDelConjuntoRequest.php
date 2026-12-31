<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Conjuntos\ModulosDelConjunto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Prende o apaga un módulo de un conjunto.
class CambiarModuloDelConjuntoRequest extends FormRequest
{
    // El permiso lo pone la ruta (modulo:conjuntos,gestionar).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'module' => ['required', 'string', Rule::in(array_keys(ModulosDelConjunto::CATALOGO))],
            'enabled' => 'required|boolean',
        ];
    }
}
