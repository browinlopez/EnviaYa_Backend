<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Traslados por estado y por si salieron de esta tienda o llegan a ella.
class FiltroDeTraslados extends FormRequest
{
    // El negocio ya lo fijó el middleware `negocio`.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'estado' => 'nullable|in:enviado,recibido,cancelado',
            'direccion' => 'nullable|in:enviados,recibidos',
        ];
    }
}
