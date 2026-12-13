<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Dar de alta un domiciliario, por uno de dos caminos.
 *
 * `required_without:user_id`: o se ata a una cuenta que ya existe, o se crea
 * con sus datos. Sin ninguno de los dos no hay a quien dar de alta.
 */
class CrearDomiciliarioInternoRequest extends FormRequest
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

    public function rules(): array
    {
        return [
            'user_id' => 'nullable|integer|exists:users,id',
            'name' => 'required_without:user_id|string|max:255',
            'email' => 'required_without:user_id|email|max:255|unique:users,email',
            'password' => 'required_without:user_id|string|min:6',
            'phone' => 'nullable|string|max:20',
            'document' => 'nullable|string|max:50',
            'available' => 'sometimes|boolean',
            // Negocios a los que queda asignado desde el alta.
            'business_ids' => 'sometimes|array',
            'business_ids.*' => 'integer|exists:businesses,id',
        ];
    }
}
