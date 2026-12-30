<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Models\Conjunto\ComplexMove;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// El apartamento no se pide: sale de la residencia.
class PedirMudanzaRequest extends FormRequest
{
    // El permiso lo pone la ruta (vive.aqui).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'direction' => ['required', Rule::in([ComplexMove::ENTRADA, ComplexMove::SALIDA])],
            'starts_at' => 'required|date',
            'plate' => 'nullable|string|max:10',
            'note' => 'nullable|string|max:200',
        ];
    }
}
