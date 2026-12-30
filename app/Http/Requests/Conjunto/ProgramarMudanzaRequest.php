<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexMove;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Una mudanza que la administración anota a nombre del apartamento.
class ProgramarMudanzaRequest extends FormRequest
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
            'tower' => 'required|string|max:30',
            'apartment' => 'required|string|max:30',
            'direction' => ['required', Rule::in([ComplexMove::ENTRADA, ComplexMove::SALIDA])],
            'starts_at' => 'required|date',
            'plate' => 'nullable|string|max:10',
            'note' => 'nullable|string|max:200',
        ];
    }
}
