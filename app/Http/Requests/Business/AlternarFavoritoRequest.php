<?php

declare(strict_types=1);

namespace App\Http\Requests\Business;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Marcar o quitar un negocio de favoritos.
 */
class AlternarFavoritoRequest extends FormRequest
{
    /*
     * El permiso lo resuelve el middleware de la ruta, que es donde vive en
     * este backend. Repetirlo aqui seria una segunda fuente de verdad sobre
     * quien puede que, y la que se olvide de actualizar sera la que mande.
     */
    public function authorize(): bool
    {
        return true;
    }

    // La app no manda user_id (lo quita sinIdentidadPropia): lo tomamos del token.
    protected function prepareForValidation(): void
    {
        if (! $this->filled('user_id') && $this->user()) {
            $this->merge(['user_id' => $this->user()->user_id]);
        }
    }

    public function rules(): array
    {
        return [
            'user_id' => 'required|integer|exists:users,id',
            'busines_id' => 'required|integer|exists:businesses,id',
        ];
    }
}
