<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Crear o corregir una torre; al corregir, cada campo es opcional. */
class TorreDelConjuntoRequest extends FormRequest
{
    // El permiso lo da el middleware de la ruta: repetirlo aquí sería otra fuente de verdad.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $crear = $this->isMethod('post');

        return [
            'code' => [$crear ? 'required' : 'sometimes', 'string', 'max:40'],
            'name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
