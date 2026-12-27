<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// Solo el nombre con que la tienda reconoce el datáfono; vacío vuelve al de los últimos del serial.
class RenombrarDatafonoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['present', 'nullable', 'string', 'max:120'],
        ];
    }
}
