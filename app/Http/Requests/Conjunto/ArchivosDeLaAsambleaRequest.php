<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Documentos para la reunión, o el acta firmada.
class ArchivosDeLaAsambleaRequest extends FormRequest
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
            'archivos' => 'required|array|min:1|max:5',
            'archivos.*' => 'file|mimes:pdf|max:5120',
        ];
    }
}
