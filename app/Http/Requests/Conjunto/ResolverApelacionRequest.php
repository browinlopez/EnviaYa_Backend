<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// La respuesta a la apelación, con el acta que la decidió.
class ResolverApelacionRequest extends FormRequest
{
    // El permiso lo pone la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['confirmar', 'reducir', 'revocar'])],
            'amount' => 'nullable|required_if:decision,reducir|numeric|min:1|max:100000000',
            'answer' => 'required|string|min:10|max:1500',
            'minutes' => 'required|string|max:60',
        ];
    }
}
