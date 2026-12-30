<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Models\Conjunto\ComplexCase;
use App\Services\FotosDeCasos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Lo que el vecino le manda a la administración; quién es y dónde vive sale de su residencia.
class EscribirALaAdministracionRequest extends FormRequest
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
            'type' => ['required', Rule::in(ComplexCase::TIPOS)],
            'subject' => 'required|string|max:200',
            'description' => 'required|string|max:4000',
            'photos' => 'nullable|array|max:'.FotosDeCasos::TOPE,
            'photos.*' => 'image|max:8192',
        ];
    }
}
