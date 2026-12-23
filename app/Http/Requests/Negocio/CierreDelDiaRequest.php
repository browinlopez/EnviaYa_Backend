<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

/** El Cierre del día: de qué día (hoy si no se dice). */
class CierreDelDiaRequest extends FormRequest
{
    /** La puerta la cuida la ruta (sesión y pertenencia al negocio). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['fecha' => 'nullable|date_format:Y-m-d|before_or_equal:today'];
    }
}
