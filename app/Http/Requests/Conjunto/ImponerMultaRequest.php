<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use App\Models\Conjunto\ComplexFine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Lo que decidió el consejo o la asamblea.
class ImponerMultaRequest extends FormRequest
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
            'amount' => 'required|numeric|min:1|max:100000000',
            'reason' => 'required|string|min:10|max:2000',
            'decided_by' => ['required', Rule::in(ComplexFine::DECIDEN)],
            'decided_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'minutes' => 'required|string|max:60',
        ];
    }
}
