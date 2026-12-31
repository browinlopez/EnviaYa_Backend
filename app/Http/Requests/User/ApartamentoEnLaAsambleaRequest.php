<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

// Por cuál apartamento responde: el suyo o uno que le dio poder.
class ApartamentoEnLaAsambleaRequest extends FormRequest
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
            'unit_id' => 'required|integer',
            'va' => 'sometimes|boolean',
        ];
    }
}
