<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// El tendero ya hizo la transferencia: el número del comprobante y una nota, ambos opcionales.
class DevolucionTransferidaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'comprobante' => 'nullable|string|max:80',
            'nota' => 'nullable|string|max:300',
        ];
    }
}
