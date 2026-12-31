<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexChargeRun;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Cobrar a mano un mes que el sistema dejó pasar.
class CobrarElMesRequest extends FormRequest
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
            'kind' => ['required', Rule::in([ComplexChargeRun::CUOTA, ComplexChargeRun::INTERES])],
            'period' => 'required|date_format:Y-m',
        ];
    }
}
