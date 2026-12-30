<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexCase;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// La respuesta de la administración; puede dejarlo resuelto de una vez.
class ResponderCasoRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'body' => 'required|string|max:2000',
            'estado' => ['nullable', Rule::in([ComplexCase::EN_GESTION, ComplexCase::RESUELTO])],
        ];
    }
}
