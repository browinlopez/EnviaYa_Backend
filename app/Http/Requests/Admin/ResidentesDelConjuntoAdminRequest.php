<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** Filtro por estado de la residencia en la lista de la central. */
class ResidentesDelConjuntoAdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'estado' => ['sometimes', 'nullable', 'in:pendiente,confirmada,rechazada'],
        ];
    }
}
