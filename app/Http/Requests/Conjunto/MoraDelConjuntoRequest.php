<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Si se cobran intereses y cuántos días de espera hay.
class MoraDelConjuntoRequest extends FormRequest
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
            'late_on' => 'required|boolean',
            'grace_days' => 'required|integer|min:0|max:30',
        ];
    }
}
