<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexIncident;
use App\Services\FotosDeCasos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// El hecho que la administración le cuenta a un apartamento, con sus evidencias.
class RegistrarLlamadoRequest extends FormRequest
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
            'category' => ['required', Rule::in(ComplexIncident::CATEGORIAS)],
            'subject' => 'required|string|max:200',
            'description' => 'required|string|max:4000',
            'happened_at' => 'required|date|before_or_equal:now|after:2020-01-01',
            'photos' => 'nullable|array|max:'.FotosDeCasos::TOPE,
            'photos.*' => 'image|max:8192',
        ];
    }
}
