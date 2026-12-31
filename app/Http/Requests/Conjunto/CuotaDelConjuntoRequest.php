<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexFeeSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Cómo se calcula la cuota y desde cuándo se cobra sola.
class CuotaDelConjuntoRequest extends FormRequest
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
            'is_on' => 'required|boolean',
            'mode' => ['required', Rule::in([ComplexFeeSetting::POR_COEFICIENTE, ComplexFeeSetting::IGUAL])],
            'month_total' => 'nullable|required_if:mode,coeficiente|numeric|min:1|max:10000000000',
            'equal_amount' => 'nullable|required_if:mode,igual|numeric|min:1|max:100000000',
            'concept' => 'required|string|min:3|max:80',
            'charge_day' => 'required|integer|min:1|max:28',
            'first_period' => 'nullable|required_if:is_on,true|date_format:Y-m',
        ];
    }
}
