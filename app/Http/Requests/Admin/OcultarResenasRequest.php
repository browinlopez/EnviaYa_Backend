<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

// Ocultar sin motivo deja a quien lo revise después sin saber por qué desapareció.
class OcultarResenasRequest extends RestaurarResenasRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return parent::rules() + ['motivo' => 'required|string|min:3|max:500'];
    }
}
