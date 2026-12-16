<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Crear o corregir un campo a medida de un tipo de negocio. */
class CampoDeTipoDeNegocioRequest extends FormRequest
{
    public const TIPOS = ['text', 'number', 'boolean', 'select'];

    // El permiso lo resuelve el middleware de la ruta; repetirlo aquí sería una segunda fuente de verdad.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'data_type' => ['required', Rule::in(self::TIPOS)],
            'options' => ['nullable', 'array'],
            'options.*' => ['string', 'max:120'],
            'required' => ['sometimes', 'boolean'],
        ];
    }

    // Las opciones solo tienen sentido en un desplegable, y «obligatorio» que no llega es «no».
    public function campo(): array
    {
        $datos = $this->validated();
        if (($datos['data_type'] ?? null) !== 'select') {
            $datos['options'] = null;
        }
        $datos['required'] = (bool) ($datos['required'] ?? false);

        return $datos;
    }
}
