<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Equipo;

use Illuminate\Foundation\Http\FormRequest;

class EntregaAlDuenoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount' => 'required|numeric|min:100|max:100000000',
            'note' => 'nullable|string|max:300',
        ];
    }
}
