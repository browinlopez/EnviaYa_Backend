<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** El selector de tiendas: texto a buscar, las ya elegidas y cuántas traer. */
class OpcionesDeNegociosRequest extends FormRequest
{
    public const LIMITE = 20;

    public const TOPE = 50;

    // El permiso lo pone el middleware `modulo:negocios` de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'buscar' => 'nullable|string|max:100',
            'ids' => ['nullable', 'string', 'regex:/^\d+(,\d+)*$/'],
            'limite' => 'nullable|integer|min:1',
        ];
    }

    public function buscar(): string
    {
        return trim((string) $this->input('buscar', ''));
    }

    /** @return list<int> */
    public function ids(): array
    {
        $ids = array_map('intval', array_filter(explode(',', (string) $this->input('ids', ''))));

        return array_slice(array_values(array_unique($ids)), 0, self::TOPE);
    }

    // Pedir más del tope no es un error: se recorta, como el `per_page` de los listados.
    public function limite(): int
    {
        return min(self::TOPE, (int) $this->input('limite', self::LIMITE));
    }
}
