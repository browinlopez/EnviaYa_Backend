<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexPaymentSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// A dónde y cómo les pagan los vecinos.
class CuentaDeRecaudoRequest extends FormRequest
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
            'bank' => 'nullable|required_with:account_number|string|max:60',
            'account_type' => ['nullable', 'required_with:account_number', Rule::in(ComplexPaymentSetting::TIPOS)],
            'account_number' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 -]+$/'],
            'holder_name' => 'nullable|string|max:120',
            'holder_id' => 'nullable|string|max:20',
            'pay_key' => 'nullable|string|max:80',
            // Solo https: el vecino lo abre para pagar.
            'pay_url' => 'nullable|url:https|max:300',
            'instructions' => 'nullable|string|max:1000',
            'due_day' => 'nullable|integer|min:1|max:31',
        ];
    }
}
