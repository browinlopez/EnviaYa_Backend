<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

// Qué se devuelve de una venta ya pagada, cuánto vuelve al estante, por qué y a dónde va la plata.
class DevolverVentaRequest extends FormRequest
{
    public const MOTIVOS = 'danado,equivocado,no_lo_quiere,vencido,otro';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // En un pedido sin `lineas` la ruta sigue cerrando la devolución en la puerta, como antes.
        $lineas = $this->esElPedidoEntero() ? 'sometimes' : 'required';

        return [
            'lineas' => "{$lineas}|array|min:1|max:100",
            'lineas.*.linea_id' => 'required|integer|min:1|distinct',
            'lineas.*.cantidad' => 'required|numeric|min:0.001|max:100000',
            'lineas.*.al_estante' => 'nullable|numeric|min:0|max:100000',
            'motivo' => 'required_with:lineas|in:'.self::MOTIVOS,
            'nota' => 'nullable|string|max:300',
            'destino' => 'nullable|in:saldo,medio_original,efectivo,transferencia',
        ];
    }

    private function esElPedidoEntero(): bool
    {
        return str_contains((string) $this->route()?->uri(), 'pedidos/') && ! $this->has('lineas');
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lineas.*.linea_id.distinct' => 'Cada producto va una sola vez en la devolución.',
            'motivo.in' => 'El motivo es dañado, equivocado, ya no lo quiere, vencido u otro.',
            'motivo.required_with' => 'Dinos por qué lo devuelve.',
        ];
    }
}
