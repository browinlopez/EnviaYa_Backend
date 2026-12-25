<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Agregar un producto del catálogo a una tienda o cambiar su precio y existencias desde el panel.
class SurtidoDeLaTiendaRequest extends FormRequest
{
    // El permiso lo pone el middleware `modulo:negocios,gestionar` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Al agregar llegan el producto y su precio; al cambiar, solo lo que se toca.
        $agrega = $this->isMethod('POST');

        return [
            'products_id' => $agrega ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'price' => [$agrega ? 'required' : 'sometimes', 'numeric', 'min:0', 'max:100000000'],
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'products_id.required' => 'Elige el producto del catálogo.',
            'price.required' => 'Pon el precio de venta.',
            'price.min' => 'El precio no puede ser negativo.',
            'amount.min' => 'Las existencias no pueden ser negativas.',
        ];
    }
}
