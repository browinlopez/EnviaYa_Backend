<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// Con un solo datáfono no hace falta decir cuál; con varios, quien cobra lo escoge.
class CobrarConDatafonoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'datafono_id' => 'sometimes|nullable|integer|min:1',
        ];
    }
}
