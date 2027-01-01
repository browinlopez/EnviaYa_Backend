<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// De una campaña enviada solo se corrige el título y el texto.
class CorregirCampanaEnviadaRequest extends FormRequest
{
    // El permiso lo pone la ruta.
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $reglas = CampanaPushRequest::reglas();

        return ['title' => $reglas['title'], 'body' => $reglas['body']];
    }
}
