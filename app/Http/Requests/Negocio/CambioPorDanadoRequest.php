<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// El cambio por dañado: qué línea, cuánto y cómo se arregla (lo mismo, devolverlo u otro producto).
class CambioPorDanadoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'linea_id' => 'required|integer|min:1',
            'cantidad' => 'required|numeric|min:0.001|max:100000',
            'modo' => 'required|in:mismo,devolver,otro',
            'destino' => 'nullable|in:saldo,medio_original,efectivo,transferencia',
            'products_id' => 'required_if:modo,otro|nullable|integer|min:1',
            'cantidad_nueva' => 'nullable|integer|min:1|max:1000',
            'nota' => 'nullable|string|max:300',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'modo.in' => 'El cambio es por el mismo producto, devolviéndolo o por otro producto.',
            'products_id.required_if' => 'Dinos por cuál producto lo cambias.',
        ];
    }
}
