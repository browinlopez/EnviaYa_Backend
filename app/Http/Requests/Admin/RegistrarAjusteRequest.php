<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Ajuste de un corte: monto con signo (positivo a favor del destinatario) y motivo obligatorio.
class RegistrarAjusteRequest extends FormRequest
{
    // El permiso lo resuelve el middleware `modulo:liquidaciones,gestionar` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount' => 'required|numeric|not_in:0|between:-9999999999,9999999999',
            'reason' => 'required|string|min:10|max:500',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'amount.not_in' => 'El ajuste no puede ser de cero.',
            'reason.min' => 'Explica el motivo con al menos 10 caracteres.',
        ];
    }

    // Los mensajes de error dicen el campo en español y no su nombre en la base.
    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'amount' => 'monto',
            'reason' => 'motivo',
        ];
    }
}
