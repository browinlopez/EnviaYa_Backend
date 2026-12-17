<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AtencionDeFallos;
use Illuminate\Foundation\Http\FormRequest;

// Por filas (`ids`) o por el grupo que muestra «Qué se rompe» (`mensaje` + `pantalla`).
class MarcarFallosRequest extends FormRequest
{
    // El permiso lo pone el middleware `modulo:fallos,gestionar` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'estado' => 'required|in:'.implode(',', AtencionDeFallos::ESTADOS),
            // Ignorar sin decir por qué es la forma de que el mismo fallo se discuta dos veces.
            'nota' => 'nullable|string|max:500|required_if:estado,ignorado',
            'ids' => 'required_without:mensaje|array|min:1|max:100',
            'ids.*' => 'integer|min:1',
            'mensaje' => 'required_without:ids|string|max:2000',
            'pantalla' => 'nullable|string|max:255',
        ];
    }
}
