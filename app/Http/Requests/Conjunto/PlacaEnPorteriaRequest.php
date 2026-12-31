<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

class PlacaEnPorteriaRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['placa' => 'required|string|min:4|max:12'];
    }
}
