<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Operacion\Settlement;
use Illuminate\Foundation\Http\FormRequest;

// Un giro de un corte aprobado (ADR-009 §2): monto, referencia y canal.
class RegistrarGiroRequest extends FormRequest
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
            'amount' => 'required|numeric|gt:0|max:9999999999',
            'reference' => 'required|string|max:100',
            'channel' => 'sometimes|string|in:'.implode(',', array_keys(Settlement::CANALES_DE_GIRO)),
        ];
    }

    // Los mensajes de error dicen el campo en español y no su nombre en la base.
    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'amount' => 'monto',
            'reference' => 'referencia',
            'channel' => 'canal',
        ];
    }
}
