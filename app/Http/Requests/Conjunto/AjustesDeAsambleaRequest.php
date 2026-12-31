<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Quórum, poderes, plazo para citar y si vota quien está en mora.
class AjustesDeAsambleaRequest extends FormRequest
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
            'quorum_percent' => 'required|numeric|min:1|max:100',
            'proxies_per_person' => 'present|nullable|integer|min:1|max:100',
            'notice_days' => 'required|integer|min:0|max:60',
            'debtors_vote' => 'required|boolean',
        ];
    }
}
