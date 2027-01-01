<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Dar por hecha a mano una devolución (QR, PSE o desde el panel de Bold) con su soporte.
class DevolucionHechaRequest extends FormRequest
{
    // El permiso lo pone el middleware `modulo:pagos,gestionar` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // El número de la transferencia o del comprobante: sin él no se puede conciliar después.
            'reference' => 'required|string|min:3|max:120',
        ];
    }

    // Los mensajes de error dicen el campo en español y no su nombre en la base.
    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'reference' => 'referencia',
        ];
    }
}
