<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexAssemblyQuestion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Lo que se pregunta y cómo se cuenta.
class VotacionRequest extends FormRequest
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
            'text' => 'required|string|max:300',
            'kind' => ['required', Rule::in([ComplexAssemblyQuestion::SI_NO, ComplexAssemblyQuestion::OPCIONES])],
            'options' => 'required_if:kind,opciones|array|min:2|max:10',
            'options.*' => 'string|filled|distinct:ignore_case|max:100',
            'basis' => ['required', Rule::in([ComplexAssemblyQuestion::POR_COEFICIENTE, ComplexAssemblyQuestion::POR_APARTAMENTO])],
            'is_secret' => 'required|boolean',
            'threshold' => 'required|numeric|min:1|max:100',
            'threshold_of' => ['required', Rule::in([ComplexAssemblyQuestion::DE_LOS_PRESENTES, ComplexAssemblyQuestion::DE_TODOS])],
        ];
    }
}
