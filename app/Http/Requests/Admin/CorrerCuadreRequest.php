<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Volver a cuadrar un día desde el panel; hoy no, porque todavía entran cobros.
class CorrerCuadreRequest extends FormRequest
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
            'fecha' => 'required|date_format:Y-m-d|before:today|after:2026-01-01',
        ];
    }
}
