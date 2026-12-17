<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

// Encender o apagar varias referencias del catálogo; el tope es el de todo lote.
class EstadoDeProductosEnLoteRequest extends LoteDeIdsRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return parent::rules() + ['state' => 'required|boolean'];
    }
}
