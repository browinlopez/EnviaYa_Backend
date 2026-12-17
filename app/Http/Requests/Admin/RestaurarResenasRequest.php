<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\ModeracionDeResenas;
use Illuminate\Foundation\Http\FormRequest;

// Una o varias: la fila y el lote usan la misma puerta; el tope de 100 es el del borrado en lote.
class RestaurarResenasRequest extends FormRequest
{
    // El permiso lo pone el middleware `modulo:resenas,gestionar` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope' => 'required|in:'.implode(',', ModeracionDeResenas::AMBITOS),
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|min:1',
        ];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_values(array_map('intval', (array) $this->validated('ids')));
    }
}
