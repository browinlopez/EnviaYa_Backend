<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexCase;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// A dónde pasa el caso; «recibido» solo lo pone el vecino al escribirlo.
class EstadoDelCasoRequest extends FormRequest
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
            'estado' => ['required', Rule::in([ComplexCase::EN_GESTION, ComplexCase::RESUELTO, ComplexCase::CERRADO])],
        ];
    }
}
