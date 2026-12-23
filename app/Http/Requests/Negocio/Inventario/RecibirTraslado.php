<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio\Inventario;

use Illuminate\Foundation\Http\FormRequest;

// Lo que llegó de cada renglón; sin `lineas` llegó todo lo enviado.
class RecibirTraslado extends FormRequest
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
            'lineas' => 'sometimes|array|max:200',
            'lineas.*.id' => 'required|integer',
            'lineas.*.cantidad' => 'required|numeric|min:0|max:1000000',
        ];
    }
}
