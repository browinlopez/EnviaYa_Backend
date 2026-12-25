<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// Los datáfonos que lleva un domiciliario; la lista vacía se los quita todos.
class DatafonosDelDomiciliarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'datafonos' => 'present|array|max:20',
            'datafonos.*' => 'integer|distinct|min:1',
        ];
    }
}
