<?php

declare(strict_types=1);

namespace App\Http\Requests\Negocio;

use Illuminate\Foundation\Http\FormRequest;

/** El historial de cierres: un periodo de fechas, por defecto los últimos 30 días. */
class CierresDelNegocioRequest extends FormRequest
{
    /** La puerta la cuida la ruta (sesión, pertenencia y que sea el dueño). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d|after_or_equal:desde',
        ];
    }
}
