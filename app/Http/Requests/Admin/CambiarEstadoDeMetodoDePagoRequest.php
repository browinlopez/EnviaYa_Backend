<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Encender o apagar un método o una forma de pago desde el panel. */
class CambiarEstadoDeMetodoDePagoRequest extends FormRequest
{
    // El permiso lo da el middleware de la ruta: repetirlo aquí sería otra fuente de verdad.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // `estado` suma «Solo cuentas de prueba»; `status` 0/1 sigue para el panel de antes.
            'status' => ['required_without:estado', 'integer', 'in:0,1'],
            'estado' => ['required_without:status', 'string', 'in:apagado,pruebas,encendido'],
        ];
    }
}
