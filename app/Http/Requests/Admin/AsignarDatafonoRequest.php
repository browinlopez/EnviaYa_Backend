<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Un datáfono de la cuenta de Bold para una tienda; el modelo sale de Bold y el nombre es opcional.
class AsignarDatafonoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'serial' => ['required', 'string', 'max:60'],
            'name' => ['nullable', 'string', 'max:120'],
        ];
    }
}
