<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Un texto de un horario; al editar, cada campo es opcional. Límites de una campaña push.
class MensajeDiarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $regla = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'title' => [$regla, 'string', 'max:120'],
            'body' => [$regla, 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
