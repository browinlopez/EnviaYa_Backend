<?php

declare(strict_types=1);

namespace App\Http\Requests\Conjunto;

use Illuminate\Foundation\Http\FormRequest;

// Un cobro de un apartamento, escrito a mano. Al corregirlo, el apartamento no cambia.
class RenglonDeCarteraRequest extends FormRequest
{
    // El permiso lo pone la ruta (conjunto:dueno).
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'torre' => ($this->isMethod('post') ? 'required' : 'nullable').'|string|max:30',
            'apartamento' => ($this->isMethod('post') ? 'required' : 'nullable').'|string|max:30',
            'concepto' => 'required|string|max:80',
            'periodo' => 'required|date_format:Y-m|after:2000-01|before:2100-01',
            'saldo' => 'required|numeric|min:0|max:1000000000',
        ];
    }
}
