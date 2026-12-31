<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// El Excel de cartera antes de guardarlo.
class RevisarCarteraRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'archivo' => 'required|file|extensions:xlsx,xls,csv|max:5120',
        ];
    }
}
