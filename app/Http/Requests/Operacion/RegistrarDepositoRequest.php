<?php

declare(strict_types=1);

namespace App\Http\Requests\Operacion;

use Illuminate\Foundation\Http\FormRequest;

// Lo registra el equipo que ya recibió la plata: nace confirmado, no pendiente como en la app.
class RegistrarDepositoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'domiciliary_id' => 'required|integer|exists:couriers,id',
            'amount' => 'required|numeric|min:1',
            'reference' => 'nullable|string|max:100',
            'deposited_at' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
        ];
    }
}
