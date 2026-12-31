<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// El presupuesto de un año: solo las categorías que cambian.
class PresupuestoDelConjuntoRequest extends FormRequest
{
    // El permiso lo pone la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'year' => 'required|integer|between:2020,2100',
            'items' => 'required|array|min:1|max:100',
            'items.*.category_id' => 'required|integer|distinct',
            'items.*.amount' => 'required|numeric|min:0|max:100000000000',
        ];
    }
}
