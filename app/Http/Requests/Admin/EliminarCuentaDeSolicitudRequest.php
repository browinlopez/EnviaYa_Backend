<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Eliminar desde el panel la cuenta que pidió la web; el permiso lo pone la ruta.
class EliminarCuentaDeSolicitudRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Quien atiende puede señalar la cuenta si el correo de la solicitud no es el de la app.
            'user_id' => 'sometimes|nullable|integer|min:1',
            'resolution' => 'sometimes|nullable|string|max:2000',
        ];
    }
}
