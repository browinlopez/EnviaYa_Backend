<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class EsperarVerificacionRequest extends FormRequest
{
    // Ruta pública: la protege la clave de espera, que solo tiene el teléfono que se registró.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'espera' => 'required|string|size:48',
        ];
    }
}
