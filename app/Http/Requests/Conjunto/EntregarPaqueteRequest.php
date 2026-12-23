<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Quién se lo llevó: el nombre basta, la portería no pide cédula para esto.
class EntregarPaqueteRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno o el turno del celador).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'delivered_to' => 'required|string|max:80',
        ];
    }
}
