<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Si los arrendatarios también ven la cartera de su apartamento.
class AjustesDeCarteraRequest extends FormRequest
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
            'arrendatarios_la_ven' => 'required|boolean',
        ];
    }
}
