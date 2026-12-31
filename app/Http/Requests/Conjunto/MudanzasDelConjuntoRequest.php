<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexMove;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Sin fechas, todo lo que viene.
class MudanzasDelConjuntoRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'estado' => ['nullable', Rule::in([ComplexMove::PENDIENTE])],
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d|after_or_equal:desde',
        ];
    }
}
