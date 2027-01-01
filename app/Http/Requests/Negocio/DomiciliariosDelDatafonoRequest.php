<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// Quién lleva un datáfono: un solo domiciliario, o la lista vacía para devolverlo al Mostrador.
class DomiciliariosDelDatafonoRequest extends FormRequest
{
    public const UNO_SOLO = 'Un datáfono lo lleva un solo domiciliario a la vez.';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // «Dárselo a todos» ya no va: es un solo aparato y está en un solo lugar.
            'todos' => ['prohibited'],
            'domiciliarios' => ['present', 'array', 'max:1'],
            'domiciliarios.*' => ['integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'todos.prohibited' => self::UNO_SOLO,
            'domiciliarios.max' => self::UNO_SOLO,
            'domiciliarios.present' => 'Escoge a qué domiciliario dárselo, o devuélvelo al mostrador.',
        ];
    }

    // null es «en el Mostrador».
    public function domiciliario(): ?int
    {
        $lista = (array) $this->validated('domiciliarios', []);

        return $lista === [] ? null : (int) $lista[0];
    }
}
