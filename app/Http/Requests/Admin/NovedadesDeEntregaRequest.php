<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\NovedadesDeEntrega;
use Illuminate\Foundation\Http\FormRequest;

/** Filtros de la lista de novedades: fechas, motivo y si el negocio ya recibió la devolución. */
class NovedadesDeEntregaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'desde' => ['sometimes', 'nullable', 'date'],
            'hasta' => ['sometimes', 'nullable', 'date', 'after_or_equal:desde'],
            'motivo' => ['sometimes', 'nullable', 'in:'.implode(',', array_keys(NovedadesDeEntrega::MOTIVOS))],
            'estado' => ['sometimes', 'nullable', 'in:devolviendo,recibida'],
            'gestion' => ['sometimes', 'nullable', 'in:pendientes,gestionadas'],
        ];
    }
}
