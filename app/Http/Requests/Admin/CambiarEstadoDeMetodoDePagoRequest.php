<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Encender o apagar un método o una forma de pago desde el panel. */
class CambiarEstadoDeMetodoDePagoRequest extends FormRequest
{
    // El permiso lo resuelve el middleware de la ruta; repetirlo aquí sería una segunda fuente de verdad.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'integer', 'in:0,1'],
        ];
    }
}
