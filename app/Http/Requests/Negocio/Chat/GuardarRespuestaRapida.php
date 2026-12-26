<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Chat;

use Illuminate\Foundation\Http\FormRequest;

// Al crear el texto es obligatorio; al editar llega solo lo que cambia.
class GuardarRespuestaRapida extends FormRequest
{
    // El negocio ya lo fijó el middleware `negocio`.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $crear = $this->isMethod('post');

        return [
            'texto' => [$crear ? 'required' : 'sometimes', 'string', 'max:300', 'regex:/\S/'],
            'orden' => 'sometimes|nullable|integer|min:0|max:1000',
            'activa' => 'sometimes|nullable|boolean',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'texto.required' => 'Escribe la respuesta.',
            'texto.regex' => 'Escribe la respuesta.',
            'texto.max' => 'La respuesta es muy larga: máximo 300 letras.',
        ];
    }
}
