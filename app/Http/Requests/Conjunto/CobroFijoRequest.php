<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Lo que ese apartamento paga además de la cuota, como el parqueadero.
class CobroFijoRequest extends FormRequest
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
            'tower' => 'required|string|max:30',
            'apartment' => 'required|string|max:30',
            'concept' => 'required|string|min:3|max:80',
            'amount' => 'required|numeric|min:1|max:100000000',
        ];
    }
}
