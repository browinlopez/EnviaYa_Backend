<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

// Quién lleva un datáfono: la lista exacta, o `todos` para dárselo de una vez a los activos.
class DomiciliariosDelDatafonoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'todos' => ['sometimes', 'boolean'],
            'domiciliarios' => ['sometimes', 'array', 'max:200'],
            'domiciliarios.*' => ['integer', 'distinct', 'min:1'],
        ];
    }

    // La lista vacía vale (se lo quita a todos); lo que no vale es no decir a quién.
    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $v) {
            if (! $this->boolean('todos') && ! $this->has('domiciliarios')) {
                $v->errors()->add('domiciliarios', 'Escoge a qué domiciliarios dárselo.');
            }
        }];
    }

    /** @return list<int>|null null es «todos los activos» */
    public function domiciliarios(): ?array
    {
        return $this->boolean('todos') ? null : array_map('intval', (array) $this->validated('domiciliarios', []));
    }
}
