<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Los plazos los pone el reglamento de cada conjunto.
class AjustesDeMultasRequest extends FormRequest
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
            'is_on' => 'required|boolean',
            'answer_days' => 'required|integer|min:3|max:30',
            'appeal_days' => 'required|integer|min:3|max:60',
        ];
    }
}
