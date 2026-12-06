<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// Descartar no mueve plata: sin nota («devuelto por fuera») nadie sabría por qué se cerró.
class DescartarCobroSinPedidoRequest extends FormRequest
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
            'nota' => 'required|string|min:5|max:500',
        ];
    }
}
