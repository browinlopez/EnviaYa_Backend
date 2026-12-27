<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// El buscador de conjuntos de «Mi negocio»: el permiso lo pone el middleware de la ruta.
class BuscarConjuntosRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return ['buscar' => 'sometimes|nullable|string|max:100'];
    }
}
